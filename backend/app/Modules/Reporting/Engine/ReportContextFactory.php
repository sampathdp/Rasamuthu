<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Collections\Services\ReceiptVisibility;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Core\Support\CostVisibility;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Services\InvoiceVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Validates report filters and applies who may see what. Every filter a report can take is
 * defined here once.
 */
class ReportContextFactory
{
    /** Filters that pick one record: name => [table, label, column shown, has public id]. */
    public const REFERENCES = [
        'branch_id' => ['branches', 'Branch', 'name', true],
        'sales_representative_id' => ['sales_representatives', 'Representative', 'name', true],
        'sales_route_id' => ['sales_routes', 'Route', 'name', true],
        'customer_id' => ['customers', 'Customer', 'name', true],
        'customer_category_id' => ['customer_categories', 'Customer category', 'name', true],
        'product_id' => ['products', 'Product', 'name', true],
        'product_category_id' => ['product_categories', 'Product category', 'name', true],
        'warehouse_id' => ['warehouses', 'Warehouse', 'name', true],
        'cash_bank_account_id' => ['cash_bank_accounts', 'Cash/bank account', 'name', true],
        'payment_method_id' => ['payment_methods', 'Payment method', 'name', false],
        'financial_year_id' => ['financial_years', 'Financial year', 'code', false],
    ];

    /** Filters with a fixed list of values: name => [label, value => label]. */
    public const CHOICES = [
        'sale_type' => ['Sale type', ['cash' => 'Cash', 'credit' => 'Credit']],
        'invoice_status' => ['Invoice status', ['draft' => 'Draft', 'posted' => 'Posted', 'cancelled' => 'Cancelled', 'reversed' => 'Reversed']],
        'payment_status' => ['Payment status', ['unpaid' => 'Unpaid', 'partial' => 'Part paid', 'paid' => 'Paid']],
        'collection_status' => ['Collection status', ['unpaid' => 'Unpaid', 'partial' => 'Part paid', 'paid' => 'Paid', 'overdue' => 'Overdue']],
        'receipt_status' => ['Receipt status', ['draft' => 'Draft', 'posted' => 'Posted', 'reversed' => 'Reversed']],
        'cheque_status' => ['Cheque status', ['in_hand' => 'In hand', 'deposited' => 'Deposited', 'cleared' => 'Cleared', 'returned' => 'Returned']],
        'return_condition' => ['Return condition', ['expired' => 'Expired', 'damaged' => 'Damaged', 'sellable' => 'Resaleable']],
    ];

    public function __construct(
        private readonly InvoiceVisibility $invoices,
        private readonly ReceiptVisibility $receipts,
        private readonly CustomerVisibility $customers,
        private readonly InventoryVisibility $stock,
    ) {}

    public function make(Report $report, Request $request): ReportContext
    {
        /** @var User $user */
        $user = $request->user();
        $names = $report->filters();

        $publicIds = [];
        foreach (self::REFERENCES as $name => [$table, , , $hasPublicId]) {
            if ($hasPublicId && in_array($name, $names, true)) {
                $publicIds[$name] = $table;
            }
        }
        PublicIdInput::toInternalIds($request, $publicIds);

        $rules = [];
        foreach ($names as $name) {
            if ($name === 'period') {
                $rules['date_from'] = ['nullable', 'date_format:Y-m-d'];
                $rules['date_to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'];
            } elseif (isset(self::REFERENCES[$name])) {
                $rules[$name] = ['nullable', 'integer', Rule::exists(self::REFERENCES[$name][0], 'id')];
            } elseif (isset(self::CHOICES[$name])) {
                $rules[$name] = ['nullable', Rule::in(array_keys(self::CHOICES[$name][1]))];
            } elseif ($name === 'as_of') {
                $rules['date_to'] = ['nullable', 'date_format:Y-m-d'];
            } elseif ($name === 'account_code') {
                $rules[$name] = ['nullable', 'string', Rule::exists('accounts', 'code')];
            }
        }
        if ($report->groupings() !== []) {
            $rules['group_by'] = ['nullable', Rule::in(array_keys($report->groupings()))];
        }

        /** @var array<string, mixed> $filters */
        $filters = array_filter($request->validate($rules), fn (mixed $value): bool => $value !== null && $value !== '');
        if ($report->groupings() !== []) {
            $filters['group_by'] ??= array_key_first($report->groupings());
        }

        $own = match ($report->scope()) {
            'invoices' => $this->invoices->restrictedRepresentativeId($user),
            'receipts' => $this->receipts->restrictedRepresentativeId($user),
            'customers' => $this->customers->restrictedRepresentativeId($user),
            'expenses' => $user->hasPermission('expenses.view_all') ? null : (int) (SalesRepresentative::query()->where('user_id', $user->id)->value('id') ?? 0),
            default => null,
        };
        $locked = BranchAccess::lockedBranchId();

        return new ReportContext(
            user: $user,
            filters: $filters,
            branchId: $locked ?? (isset($filters['branch_id']) ? (int) $filters['branch_id'] : null),
            representativeId: $own ?? (isset($filters['sales_representative_id']) ? (int) $filters['sales_representative_id'] : null),
            warehouseIds: $this->stock->restrictedWarehouseIds($user),
            seesCost: $user->hasPermission(CostVisibility::PERMISSION),
            today: BusinessClock::todayString(),
        );
    }

    /**
     * The filters in force, in words, for the screen and the exported file.
     *
     * @return list<array{name: string, label: string, value: string}>
     */
    public function describe(Report $report, ReportContext $context): array
    {
        $active = [];
        foreach ($report->filters() as $name) {
            if ($name === 'period') {
                $active[] = ['name' => 'period', 'label' => 'Period', 'value' => "{$context->from()} to {$context->to()}"];

                continue;
            }

            if ($name === 'as_of') {
                $active[] = ['name' => 'as_of', 'label' => 'As at', 'value' => $context->to()];

                continue;
            }

            $value = $context->get($name);
            if ($value === null) {
                continue;
            }

            if (isset(self::REFERENCES[$name])) {
                [$table, $label, $column] = self::REFERENCES[$name];
                $active[] = ['name' => $name, 'label' => $label, 'value' => (string) (DB::table($table)->where('id', $value)->value($column) ?? 'None')];
            } elseif (isset(self::CHOICES[$name])) {
                [$label, $options] = self::CHOICES[$name];
                $active[] = ['name' => $name, 'label' => $label, 'value' => $options[$value]];
            } else {
                $active[] = ['name' => $name, 'label' => 'Account', 'value' => (string) $value];
            }
        }

        if ($report->groupings() !== []) {
            $active[] = ['name' => 'group_by', 'label' => 'Grouped by', 'value' => $report->groupings()[$context->get('group_by')]];
        }

        return $active;
    }
}
