<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Exceptions\InsufficientStockException;
use App\Modules\Inventory\Models\InventoryBalance;
use App\Modules\Inventory\Models\InventoryValuation;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ONLY component that changes stock.
 *
 * For each batch of movements belonging to one source document it, atomically:
 *  1. validates products, warehouses and locations;
 *  2. locks the affected valuation rows and balance rows with SELECT ... FOR UPDATE in a
 *     deterministic (sorted) order - concurrent postings serialise per product/warehouse and
 *     cannot deadlock against each other, and overselling is impossible;
 *  3. costs outbound quantities from the oldest stock layers first (FIFO, StockLayerService);
 *  4. rejects movements that would make stock negative, except a sale within the product's
 *     negative stock limit;
 *  5. appends immutable stock_movements rows and updates the balance/valuation projections.
 *
 * Because projections are only changed here, in the same transaction as the ledger insert,
 * they cannot drift from the ledger; InventoryReconciliationService proves it.
 */
class InventoryLedgerService
{
    public function __construct(private readonly StockLayerService $layers) {}

    /**
     * @param  list<StockMovementData>  $movements
     * @return list<StockMovement>
     */
    public function post(string $sourceType, int $sourceId, ?string $sourceReference, string $movementDate, array $movements): array
    {
        if ($movements === []) {
            return [];
        }

        return DB::transaction(function () use ($sourceType, $sourceId, $sourceReference, $movementDate, $movements): array {
            [$products, $warehouses] = $this->validate($movements);

            $valuations = $this->lockValuations($movements);
            $balances = $this->lockBalances($movements);

            $posted = [];
            foreach ($movements as $movement) {
                $inherited = $movement->inheritCostFromIndex !== null ? ($posted[$movement->inheritCostFromIndex] ?? null) : null;
                $posted[] = $this->apply(
                    $movement,
                    $inherited,
                    $products->get($movement->productId),
                    $warehouses->get($movement->warehouseId),
                    $valuations[$this->valuationKey($movement)],
                    $balances[$this->balanceKey($movement)],
                    $sourceType,
                    $sourceId,
                    $sourceReference,
                    $movementDate,
                );
            }

            return $posted;
        });
    }

    /**
     * Posts the exact opposite of every movement of a source document, layer by layer. Each original movement can be reversed once (unique reverses_movement_id).
     *
     * @return list<StockMovement>
     */
    public function reverseSource(string $sourceType, int $sourceId, string $movementDate): array
    {
        return DB::transaction(function () use ($sourceType, $sourceId, $movementDate): array {
            $originals = StockMovement::query()
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->whereNull('reverses_movement_id')
                ->orderBy('id')
                ->get();

            if ($originals->isEmpty()) {
                throw new BusinessRuleException('NOTHING_TO_REVERSE', 'The document has no stock movements to reverse.');
            }

            // Reverse inbound first-in-last-out so outbound checks see the restored stock last.
            $data = $originals->sortByDesc('id')->map(fn (StockMovement $original): StockMovementData => new StockMovementData(
                productId: (int) $original->product_id,
                warehouseId: (int) $original->warehouse_id,
                locationId: (int) $original->location_id,
                quantity: (string) Decimal::of($original->quantity)->negated(),
                movementType: MovementType::Reversal,
                enteredUnitId: (int) $original->entered_unit_id,
                enteredQuantity: (string) Decimal::of($original->entered_quantity)->negated(),
                conversionFactor: (string) $original->conversion_factor,
                unitCost: (string) $original->unit_cost,
                batchId: $original->batch_id !== null ? (int) $original->batch_id : null,
                sourceLineId: (int) $original->id,
                counterpartWarehouseId: $original->counterpart_warehouse_id,
            ))->values()->all();

            return $this->post($sourceType, $sourceId, $originals->first()->source_reference, $movementDate, $data);
        });
    }

    /**
     * Available quantity in a warehouse (all locations/batches), without locking.
     */
    public function availableQuantity(int $productId, int $warehouseId): string
    {
        $quantity = InventoryBalance::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->selectRaw('COALESCE(SUM(quantity_on_hand - quantity_reserved), 0) AS available')
            ->value('available');

        return (string) Decimal::quantity($quantity);
    }

    /**
     * @param  list<StockMovementData>  $movements
     * @return array{0: Collection<int, Product>, 1: Collection<int, Warehouse>}
     */
    private function validate(array $movements): array
    {
        $products = Product::query()->whereIn('id', array_unique(array_map(fn ($m) => $m->productId, $movements)))->get()->keyBy('id');
        $warehouses = Warehouse::query()->whereIn('id', array_unique(array_map(fn ($m) => $m->warehouseId, $movements)))->get()->keyBy('id');
        $locations = WarehouseLocation::query()->whereIn('id', array_unique(array_map(fn ($m) => $m->locationId, $movements)))->get()->keyBy('id');

        foreach ($movements as $movement) {
            $product = $products->get($movement->productId);
            $warehouse = $warehouses->get($movement->warehouseId);
            $location = $locations->get($movement->locationId);

            if ($product === null || ! $product->is_stock_tracked) {
                throw new BusinessRuleException('PRODUCT_NOT_STOCKED', "Product #{$movement->productId} does not exist or is not stock tracked.");
            }
            if ($warehouse === null || ! $warehouse->is_active) {
                throw new BusinessRuleException('WAREHOUSE_INACTIVE', "Warehouse #{$movement->warehouseId} does not exist or is inactive.");
            }
            if ($product->branch_id !== null && (int) $product->branch_id !== (int) $warehouse->branch_id) {
                throw new BusinessRuleException('BRANCH_MISMATCH', "Product {$product->code} belongs to another branch than warehouse {$warehouse->code}.");
            }
            if ($location === null || (int) $location->warehouse_id !== $warehouse->id) {
                throw new BusinessRuleException('LOCATION_MISMATCH', "Location #{$movement->locationId} does not belong to warehouse {$warehouse->code}.");
            }
            if (Decimal::of($movement->quantity)->isZero()) {
                throw new BusinessRuleException('ZERO_QUANTITY', "Movement quantity for {$product->code} cannot be zero.");
            }
            if ($product->is_batch_tracked && $movement->batchId === null) {
                throw new BusinessRuleException('BATCH_REQUIRED', "Product {$product->code} is batch tracked; a batch is required.");
            }
            if ($movement->unitCost !== null && Decimal::of($movement->unitCost)->isNegative()) {
                throw new BusinessRuleException('NEGATIVE_COST', 'Unit cost cannot be negative.');
            }
        }

        return [$products, $warehouses];
    }

    /**
     * @param  list<StockMovementData>  $movements
     * @return array<string, InventoryValuation>
     */
    private function lockValuations(array $movements): array
    {
        $keys = [];
        foreach ($movements as $movement) {
            $keys[$this->valuationKey($movement)] = [$movement->productId, $movement->warehouseId];
        }
        ksort($keys, SORT_NATURAL);

        // Only missing rows are inserted: INSERT IGNORE on an existing row takes a shared lock
        // that two transactions would then both try to upgrade, which deadlocks.
        $existing = InventoryValuation::query()
            ->where(function ($query) use ($keys): void {
                foreach ($keys as [$productId, $warehouseId]) {
                    $query->orWhere(fn ($q) => $q->where('product_id', $productId)->where('warehouse_id', $warehouseId));
                }
            })
            ->get(['product_id', 'warehouse_id'])
            ->map(fn (InventoryValuation $v): string => $v->product_id.'|'.$v->warehouse_id)
            ->all();
        $missing = array_filter($keys, fn (array $key): bool => ! in_array($key[0].'|'.$key[1], $existing, true));

        if ($missing !== []) {
            $now = now();
            InventoryValuation::query()->insertOrIgnore(array_values(array_map(fn (array $key): array => [
                'product_id' => $key[0], 'warehouse_id' => $key[1], 'quantity' => 0, 'total_value' => 0,
                'average_unit_cost' => 0, 'created_at' => $now, 'updated_at' => $now,
            ], $missing)));
        }

        $locked = [];
        foreach ($keys as $key => [$productId, $warehouseId]) {
            $locked[$key] = InventoryValuation::query()
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->firstOrFail();
        }

        return $locked;
    }

    /**
     * @param  list<StockMovementData>  $movements
     * @return array<string, InventoryBalance>
     */
    private function lockBalances(array $movements): array
    {
        $keys = [];
        foreach ($movements as $movement) {
            $keys[$this->balanceKey($movement)] = $movement;
        }
        ksort($keys, SORT_NATURAL);

        $existing = InventoryBalance::query()
            ->where(function ($query) use ($keys): void {
                foreach ($keys as $m) {
                    $query->orWhere(fn ($q) => $q->where('product_id', $m->productId)->where('warehouse_id', $m->warehouseId)
                        ->where('location_id', $m->locationId)->where('batch_key', $m->batchId ?? 0));
                }
            })
            ->get(['product_id', 'warehouse_id', 'location_id', 'batch_key'])
            ->map(fn (InventoryBalance $b): string => implode('|', [$b->product_id, $b->warehouse_id, $b->location_id, $b->batch_key]))
            ->all();
        $missing = array_filter($keys, fn (StockMovementData $m): bool => ! in_array(
            implode('|', [$m->productId, $m->warehouseId, $m->locationId, $m->batchId ?? 0]), $existing, true));

        if ($missing !== []) {
            $now = now();
            InventoryBalance::query()->insertOrIgnore(array_values(array_map(fn (StockMovementData $m): array => [
                'product_id' => $m->productId, 'warehouse_id' => $m->warehouseId, 'location_id' => $m->locationId,
                'batch_id' => $m->batchId, 'quantity_on_hand' => 0, 'quantity_reserved' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ], $missing)));
        }

        $locked = [];
        foreach ($keys as $key => $movement) {
            $locked[$key] = InventoryBalance::query()
                ->where('product_id', $movement->productId)
                ->where('warehouse_id', $movement->warehouseId)
                ->where('location_id', $movement->locationId)
                ->where('batch_key', $movement->batchId ?? 0)
                ->lockForUpdate()
                ->firstOrFail();
        }

        return $locked;
    }

    private function apply(
        StockMovementData $movement,
        ?StockMovement $inheritedFrom,
        Product $product,
        Warehouse $warehouse,
        InventoryValuation $valuation,
        InventoryBalance $balance,
        string $sourceType,
        int $sourceId,
        ?string $sourceReference,
        string $movementDate,
    ): StockMovement {
        $quantity = Decimal::quantity($movement->quantity);
        $valuationQuantity = Decimal::of($valuation->quantity);
        $valuationValue = Decimal::of($valuation->total_value);
        $bucketQuantity = Decimal::of($balance->quantity_on_hand);

        // Only a sale may go below zero, and never for batch tracked stock: there is no batch to owe.
        $shortLimit = $movement->movementType === MovementType::SalesIssue && $movement->batchId === null
            ? Decimal::of($product->negative_stock_limit)
            : BigDecimal::zero();
        $floor = $shortLimit->negated();

        if ($quantity->isNegative() && ($bucketQuantity->plus($quantity)->isLessThan($floor) || $valuationQuantity->plus($quantity)->isLessThan($floor))) {
            throw InsufficientStockException::for(
                $product->code,
                $warehouse->code,
                (string) Decimal::quantity($bucketQuantity),
                (string) $quantity->negated(),
            );
        }

        $fallbackCost = Decimal::cost($valuation->average_unit_cost);
        if ($fallbackCost->isZero() && $quantity->isNegative()) {
            $fallbackCost = Decimal::cost($product->standard_cost);
        }
        $parts = $this->layers->plan($movement, $quantity, $movementDate, $fallbackCost, $inheritedFrom, $shortLimit->isPositive());
        $totalCost = BigDecimal::zero();
        foreach ($parts as $part) {
            $totalCost = $totalCost->plus($part->value);
        }
        $unitCost = Decimal::cost(Decimal::divide($totalCost, $quantity, 6));

        $newValuationQuantity = $valuationQuantity->plus($quantity);
        $newValuationValue = $valuationValue->plus($totalCost);
        $newBucketQuantity = $bucketQuantity->plus($quantity);

        $averageCost = $newValuationQuantity->isPositive()
            ? Decimal::divide($newValuationValue, $newValuationQuantity, 6)
            : $unitCost;

        try {
            $stockMovement = StockMovement::query()->create([
                'posting_key' => $this->postingKey($sourceType, $sourceId, $movement),
                'movement_type' => $movement->movementType,
                'product_id' => $movement->productId,
                'warehouse_id' => $movement->warehouseId,
                'location_id' => $movement->locationId,
                'batch_id' => $movement->batchId,
                'counterpart_warehouse_id' => $movement->counterpartWarehouseId,
                'quantity' => (string) $quantity,
                'entered_unit_id' => $movement->enteredUnitId,
                'entered_quantity' => (string) Decimal::quantity($movement->enteredQuantity),
                'conversion_factor' => $movement->conversionFactor,
                'unit_cost' => (string) $unitCost,
                'total_cost' => (string) Decimal::value($totalCost),
                'bucket_quantity_after' => (string) Decimal::quantity($newBucketQuantity),
                'valuation_quantity_after' => (string) Decimal::quantity($newValuationQuantity),
                'valuation_value_after' => (string) Decimal::value($newValuationValue),
                'movement_date' => $movementDate,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_line_id' => $movement->sourceLineId,
                'source_reference' => $sourceReference,
                'reverses_movement_id' => $movement->movementType === MovementType::Reversal ? $movement->sourceLineId : null,
                'created_by' => Auth::id(),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            throw new BusinessRuleException('DUPLICATE_STOCK_POSTING', "Stock for {$sourceType}#{$sourceId} has already been posted.", status: 409, previous: $exception);
        }

        $this->layers->record($stockMovement, $parts);

        $valuation->forceFill([
            'quantity' => (string) Decimal::quantity($newValuationQuantity),
            'total_value' => (string) Decimal::value($newValuationValue),
            'average_unit_cost' => (string) Decimal::cost($averageCost),
            'last_stock_movement_id' => $stockMovement->id,
        ])->save();

        $balance->forceFill([
            'quantity_on_hand' => (string) Decimal::quantity($newBucketQuantity),
            'last_stock_movement_id' => $stockMovement->id,
        ])->save();

        return $stockMovement;
    }

    private function valuationKey(StockMovementData $movement): string
    {
        return sprintf('%012d:%012d', $movement->productId, $movement->warehouseId);
    }

    private function balanceKey(StockMovementData $movement): string
    {
        return sprintf('%012d:%012d:%012d:%012d', $movement->productId, $movement->warehouseId, $movement->locationId, $movement->batchId ?? 0);
    }

    private function postingKey(string $sourceType, int $sourceId, StockMovementData $movement): string
    {
        $key = implode(':', [
            $sourceType, $sourceId, $movement->sourceLineId ?? 0, $movement->movementType->value,
            $movement->warehouseId, $movement->locationId, $movement->batchId ?? 0,
        ]);

        return strlen($key) <= 191 ? $key : Str::limit($key, 120, '').':'.hash('sha256', $key);
    }
}
