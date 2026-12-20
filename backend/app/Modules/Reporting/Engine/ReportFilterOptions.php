<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Collections\Services\ReceiptVisibility;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Sales\Services\InvoiceVisibility;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The choices behind the filter dropdowns, limited the same way the reports are. Customers and
 * products are not listed: the screen searches for those through their own endpoints.
 */
class ReportFilterOptions
{
    public function __construct(
        private readonly ReportCatalogue $catalogue,
        private readonly InvoiceVisibility $invoices,
        private readonly ReceiptVisibility $receipts,
        private readonly CustomerVisibility $customers,
        private readonly InventoryVisibility $stock,
    ) {}

    /**
     * @return array{references: array<string, list<array{value: string, label: string}>>, choices: array<string, array{label: string, options: array<string, string>}>, financial_years: list<array{code: string, start_date: string, end_date: string}>}
     */
    public function for(User $user): array
    {
        $names = [];
        foreach ($this->catalogue->permitted($user) as $report) {
            array_push($names, ...$report->filters());
        }
        $names = array_unique($names);
        $branchId = BranchAccess::lockedBranchId();
        $own = $this->invoices->restrictedRepresentativeId($user)
            ?? $this->receipts->restrictedRepresentativeId($user)
            ?? $this->customers->restrictedRepresentativeId($user);
        $warehouseIds = $this->stock->restrictedWarehouseIds($user);

        $lists = [
            'branch_id' => fn (): Builder => DB::table('branches')->whereNull('deleted_at')
                ->when($branchId !== null, fn (Builder $q) => $q->where('id', $branchId)),
            'sales_representative_id' => fn (): Builder => DB::table('sales_representatives')->whereNull('deleted_at')
                ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId))
                ->when($own !== null, fn (Builder $q) => $q->where('id', $own)),
            'sales_route_id' => fn (): Builder => DB::table('sales_routes')
                ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId)),
            'customer_category_id' => fn (): Builder => DB::table('customer_categories'),
            'product_category_id' => fn (): Builder => DB::table('product_categories')->whereNull('deleted_at'),
            'warehouse_id' => fn (): Builder => DB::table('warehouses')->whereNull('deleted_at')
                ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId))
                ->when($warehouseIds !== null, fn (Builder $q) => $q->whereIn('id', $warehouseIds)),
            'cash_bank_account_id' => fn (): Builder => DB::table('cash_bank_accounts')
                ->when($branchId !== null, fn (Builder $q) => $q->where(fn (Builder $inner) => $inner->whereNull('branch_id')->orWhere('branch_id', $branchId))),
            'payment_method_id' => fn (): Builder => DB::table('payment_methods'),
            'account_code' => fn (): Builder => DB::table('accounts'),
        ];

        $references = [];
        foreach ($lists as $name => $query) {
            if (! in_array($name, $names, true)) {
                continue;
            }

            // The id sent back in a filter: the public id where the table has one.
            $value = match ($name) {
                'payment_method_id' => 'id',
                'account_code' => 'code',
                default => 'ulid',
            };
            $label = $name === 'account_code' ? "CONCAT(code, ' ', name)" : 'name';

            $references[$name] = $query()
                ->selectRaw("{$value} AS value, {$label} AS label")
                ->orderByRaw($name === 'account_code' ? 'code' : 'name')
                ->get()
                ->map(fn (object $row): array => ['value' => (string) $row->value, 'label' => (string) $row->label])
                ->all();
        }

        $choices = [];
        foreach (ReportContextFactory::CHOICES as $name => [$label, $options]) {
            if (in_array($name, $names, true)) {
                $choices[$name] = ['label' => $label, 'options' => $options];
            }
        }

        $years = DB::table('financial_years')->orderByDesc('start_date')->get(['code', 'start_date', 'end_date'])
            ->map(fn (object $year): array => ['code' => $year->code, 'start_date' => substr((string) $year->start_date, 0, 10), 'end_date' => substr((string) $year->end_date, 0, 10)])
            ->all();

        return ['references' => $references, 'choices' => $choices, 'financial_years' => array_values($years)];
    }
}
