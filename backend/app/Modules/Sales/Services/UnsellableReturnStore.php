<?php

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Models\SalesReturnItem;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Where expired and damaged customer returns are kept: the branch's warehouse of type "damaged"
 * (for example "Wellawaya Returns & Damages").
 *
 * They are held there at zero cost. Their cost stays in cost of goods sold, so the loss is
 * already in the books and writing the goods off later changes quantities only.
 */
class UnsellableReturnStore
{
    public function __construct(
        private readonly InventoryLedgerService $inventory,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Null when the branch has no active store. The return is then still accepted and only
     * credits the customer, so a missing store never blocks a representative's sync.
     */
    public function forBranch(int $branchId): ?Warehouse
    {
        return Warehouse::query()
            ->where('branch_id', $branchId)
            ->where('warehouse_type', WarehouseType::Damaged->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();
    }

    public function accepts(Product $product, ?int $batchId): bool
    {
        return $product->is_stock_tracked && (! $product->is_batch_tracked || $batchId !== null);
    }

    /**
     * Expired and damaged lines of posted returns that were recorded before these goods had a store.
     *
     * @return list<SalesReturnItem>
     */
    public function linesOutsideStore(): array
    {
        return array_values(SalesReturnItem::query()
            ->with('product')
            ->join('sales_returns as r', 'r.id', '=', 'sales_return_items.sales_return_id')
            ->join('warehouses as w', 'w.id', '=', 'sales_return_items.return_warehouse_id')
            ->where('r.status', DocumentStatus::Posted->value)
            ->where('sales_return_items.stock_condition', '<>', 'sellable')
            ->where('w.warehouse_type', '<>', WarehouseType::Damaged->value)
            ->orderBy('sales_return_items.id')
            ->get('sales_return_items.*')
            ->all());
    }

    /**
     * Puts one already posted line into the store. A line that was restocked as sellable is first
     * taken back out of the warehouse it went into, and its condition is corrected. Customer
     * credit and the journal are not touched.
     */
    public function moveIn(SalesReturnItem $line, string $condition): Warehouse
    {
        return DB::transaction(function () use ($line, $condition): Warehouse {
            $line = SalesReturnItem::query()->with('product')->lockForUpdate()->findOrFail($line->id);
            $return = SalesReturn::query()->findOrFail($line->sales_return_id);
            $store = $this->forBranch((int) $return->branch_id)
                ?? throw new BusinessRuleException('NO_DAMAGED_WAREHOUSE', "{$return->return_number}: the branch has no active warehouse of type \"damaged\".");
            if ($return->status !== DocumentStatus::Posted || (int) $line->return_warehouse_id === (int) $store->id) {
                throw new BusinessRuleException('RETURN_LINE_NOT_MOVABLE', "{$return->return_number} line {$line->line_number} is not posted or is already in {$store->name}.");
            }
            $batchId = $line->batch_id !== null ? (int) $line->batch_id : null;
            if (! $this->accepts($line->product, $batchId)) {
                throw new BusinessRuleException('RETURN_LINE_NOT_MOVABLE', "{$line->product->code} is not stock tracked, or needs a batch that the return does not have.");
            }

            $before = ['stock_condition' => $line->stock_condition, 'return_warehouse_id' => (int) $line->return_warehouse_id];
            $movements = [];
            $restocked = StockMovement::query()
                ->where('source_type', SalesReturn::SOURCE_TYPE)->where('source_id', $return->id)
                ->where('source_line_id', $line->id)->where('movement_type', MovementType::SalesReturn->value)
                ->first();
            if ($restocked !== null) {
                if (! Decimal::of($restocked->total_cost)->isZero()) {
                    throw new BusinessRuleException('RETURN_LINE_HAS_COST', "{$return->return_number} line {$line->line_number} was restocked with a cost in the accounts; use a damage sheet (stock transfer) instead.");
                }
                $movements[] = new StockMovementData(
                    productId: (int) $restocked->product_id,
                    warehouseId: (int) $restocked->warehouse_id,
                    locationId: (int) $restocked->location_id,
                    quantity: (string) Decimal::of($restocked->quantity)->negated(),
                    movementType: MovementType::Reversal,
                    enteredUnitId: (int) $restocked->entered_unit_id,
                    enteredQuantity: (string) Decimal::of($restocked->entered_quantity)->negated(),
                    conversionFactor: (string) $restocked->conversion_factor,
                    unitCost: (string) $restocked->unit_cost,
                    batchId: $restocked->batch_id !== null ? (int) $restocked->batch_id : null,
                    sourceLineId: (int) $restocked->id,
                );
            }
            $movements[] = $this->receipt($store, $line);
            $this->inventory->post(SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number, $return->return_date->toDateString(), $movements);

            $line->forceFill([
                'stock_condition' => $condition,
                'return_warehouse_id' => $store->id,
                'return_location_id' => $store->defaultLocationId(),
            ])->save();
            $this->auditLogger->record('sales_return_moved_to_damaged_store', 'sales', $return, oldValues: $before, newValues: [
                'line_number' => $line->line_number, 'stock_condition' => $condition, 'return_warehouse_id' => (int) $store->id,
            ]);

            return $store;
        });
    }

    public function receipt(Warehouse $store, SalesReturnItem $line): StockMovementData
    {
        return new StockMovementData(
            productId: (int) $line->product_id,
            warehouseId: (int) $store->id,
            locationId: $store->defaultLocationId(),
            quantity: (string) $line->base_quantity,
            movementType: MovementType::SalesReturn,
            enteredUnitId: (int) $line->unit_id,
            enteredQuantity: (string) $line->quantity,
            conversionFactor: (string) $line->conversion_factor,
            unitCost: '0',
            batchId: $line->batch_id !== null ? (int) $line->batch_id : null,
            sourceLineId: (int) $line->id,
        );
    }
}
