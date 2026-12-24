<?php

namespace App\Modules\Products\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Database\ReferenceGuard;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductUnit;
use App\Modules\Sales\Models\FreeIssueScheme;
use App\Modules\Sales\Services\FreeIssueSchemeService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for products and their alternative units (product_units).
 *
 * Stock, valuation and document quantities are stored in the product's base unit. Once stock
 * has moved, the base unit and the stock/batch tracking flags are locked: changing them would
 * change the meaning of the existing ledger. Everything else may change; documents keep the
 * values they were created with because they store their own quantities, prices and costs.
 */
class ProductService
{
    /** Fields locked once the product has stock movements. */
    private const LEDGER_LOCKED_FIELDS = ['base_unit_id', 'is_stock_tracked', 'is_batch_tracked'];

    /**
     * Price history and free-issue rules are owned by the product and do not count as
     * transactional usage. Another product giving this one away is checked separately.
     */
    private const ARCHIVE_IGNORED_TABLES = ['product_prices', 'free_issue_schemes'];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly ReferenceGuard $references,
        private readonly UnitConversionService $conversions,
        private readonly FreeIssueSchemeService $freeIssues,
    ) {}

    /**
     * @param  array<string, mixed>  $data  product columns plus optional "units" and "free_issue"
     */
    public function create(array $data): Product
    {
        return DB::transaction(function () use ($data): Product {
            $units = $data['units'] ?? null;
            $freeIssue = $data['free_issue'] ?? null;
            unset($data['units'], $data['free_issue']);

            $data['branch_id'] ??= $this->defaultBranchId();

            $product = Product::query()->create($data + ['status' => MasterDataStatus::Active->value])->refresh();
            if ($units !== null) {
                $this->replaceUnits($product, $units);
            }
            $this->assertUnitsConvertible($product);
            if ($freeIssue !== null) {
                $this->freeIssues->set($product, $freeIssue);
            }

            $this->auditLogger->record('product_created', 'master_data', $product, newValues: $product->only(array_keys($data)) + ($units !== null ? ['units' => $units] : []));

            return $product;
        });
    }

    /**
     * @param  array<string, mixed>  $data  product columns plus optional "units" and "free_issue"
     */
    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $units = $data['units'] ?? null;
            // Absent leaves the free issue as it is; null removes it.
            $hasFreeIssue = array_key_exists('free_issue', $data);
            $freeIssue = $data['free_issue'] ?? null;
            unset($data['units'], $data['free_issue']);

            $product->fill($data);
            if ($product->isDirty('branch_id') && DB::table('stock_movements')->where('product_id', $product->id)->exists()) {
                throw new BusinessRuleException('PRODUCT_HAS_STOCK_HISTORY', "Product {$product->code} has stock movements; its branch can no longer change.", ['fields' => ['branch_id']], 409);
            }
            $locked = array_values(array_filter(self::LEDGER_LOCKED_FIELDS, fn (string $field): bool => $product->isDirty($field)));
            if ($locked !== [] && DB::table('stock_movements')->where('product_id', $product->id)->exists()) {
                throw new BusinessRuleException('PRODUCT_HAS_STOCK_HISTORY', "Product {$product->code} has stock movements; the base unit and tracking settings can no longer change.", ['fields' => $locked], 409);
            }

            if ($product->isDirty()) {
                $this->auditLogger->recordModelChanges('product_updated', 'master_data', $product);
                $product->save();
            }

            if ($units !== null) {
                $before = $this->unitSnapshot($product);
                $this->replaceUnits($product, $units);
                $after = $this->unitSnapshot($product);
                if ($before !== $after) {
                    $this->auditLogger->record('product_units_changed', 'master_data', $product, ['units' => $before], ['units' => $after]);
                }
            }
            $this->assertUnitsConvertible($product);
            if ($hasFreeIssue) {
                $this->freeIssues->set($product, $freeIssue);
            }

            return $product;
        });
    }

    public function setStatus(Product $product, MasterDataStatus $status): Product
    {
        return DB::transaction(function () use ($product, $status): Product {
            if ($product->status === $status->value) {
                return $product;
            }
            $product->status = $status->value;
            $this->auditLogger->recordModelChanges($status === MasterDataStatus::Active ? 'product_activated' : 'product_deactivated', 'master_data', $product);
            $product->save();

            return $product;
        });
    }

    /**
     * Archives (soft-deletes) a product that has never been used in a transaction. Used
     * products must be deactivated instead so their history stays intact.
     */
    public function archive(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $usedIn = $this->references->usages('products', (int) $product->id, self::ARCHIVE_IGNORED_TABLES);
            if (FreeIssueScheme::query()->where('free_product_id', $product->id)->where('product_id', '!=', $product->id)->where('is_active', true)->exists()) {
                $usedIn[] = 'free_issue_schemes';
            }
            if ($usedIn !== []) {
                throw new BusinessRuleException('RECORD_IN_USE', "Product {$product->code} is used in transactions and cannot be archived. Deactivate it instead.", ['used_in' => $usedIn], 409);
            }

            $this->auditLogger->record('product_archived', 'master_data', $product, $product->only(['code', 'name', 'status']));
            $this->freeIssues->set($product, null);
            $product->delete();
        });
    }

    /**
     * The branch of a product created without one: the only active branch, otherwise the
     * creator's default branch. With several branches and neither, the caller must choose.
     */
    private function defaultBranchId(): ?int
    {
        $active = Branch::query()->where('is_active', true)->limit(2)->pluck('id');
        if ($active->count() < 2) {
            return $active->first();
        }

        $own = Auth::user()?->default_branch_id;
        if ($own === null) {
            throw new BusinessRuleException('BRANCH_REQUIRED', 'Choose the branch of the product.');
        }

        return (int) $own;
    }

    /**
     * Replaces the product's alternative units with the given set. Conversion factors are
     * taken as entered; the base unit, if listed, must have factor 1.
     *
     * @param  list<array{unit_id: int, factor_to_base: string, barcode?: string|null, is_sales_unit?: bool, is_purchase_unit?: bool}>  $units
     */
    private function replaceUnits(Product $product, array $units): void
    {
        ProductUnit::query()->where('product_id', $product->id)->delete();

        foreach ($units as $unit) {
            if ((int) $unit['unit_id'] === (int) $product->base_unit_id && ! Decimal::equals((string) $unit['factor_to_base'], '1')) {
                throw new BusinessRuleException('BASE_UNIT_FACTOR_INVALID', 'The base unit always converts with factor 1.');
            }

            ProductUnit::query()->create([
                'product_id' => $product->id,
                'unit_id' => $unit['unit_id'],
                'factor_to_base' => $unit['factor_to_base'],
                'barcode' => $unit['barcode'] ?? null,
                'is_sales_unit' => $unit['is_sales_unit'] ?? true,
                'is_purchase_unit' => $unit['is_purchase_unit'] ?? true,
            ]);
        }
    }

    /**
     * The sales and purchase units must convert to the base unit, otherwise invoicing and
     * receiving would fail at posting time.
     */
    private function assertUnitsConvertible(Product $product): void
    {
        foreach (['sales_unit_id', 'purchase_unit_id'] as $field) {
            if ($product->{$field} !== null) {
                $this->conversions->factorToBase($product, (int) $product->{$field});
            }
        }
    }

    /**
     * @return list<array{unit_id: int, factor_to_base: string, barcode: string|null, is_sales_unit: bool, is_purchase_unit: bool}>
     */
    private function unitSnapshot(Product $product): array
    {
        return ProductUnit::query()
            ->where('product_id', $product->id)
            ->orderBy('unit_id')
            ->get()
            ->map(fn (ProductUnit $unit): array => [
                'unit_id' => (int) $unit->unit_id,
                'factor_to_base' => (string) $unit->factor_to_base,
                'barcode' => $unit->barcode,
                'is_sales_unit' => $unit->is_sales_unit,
                'is_purchase_unit' => $unit->is_purchase_unit,
            ])
            ->values()
            ->all();
    }
}
