<?php

namespace App\Modules\Inventory\Data;

use App\Modules\Inventory\Enums\MovementType;

/**
 * A requested stock change in the product's BASE unit. Positive quantity = into the bucket,
 * negative = out of it. unitCost is required for priced receipts (purchases, opening stock);
 * when null the current weighted-average cost of the product/warehouse is used.
 * inheritCostFromIndex points to an earlier movement in the same batch whose total cost this
 * inbound movement takes over exactly (used by transfers so value moves without rounding).
 */
final readonly class StockMovementData
{
    public function __construct(
        public int $productId,
        public int $warehouseId,
        public int $locationId,
        public string $quantity,
        public MovementType $movementType,
        public int $enteredUnitId,
        public string $enteredQuantity,
        public string $conversionFactor = '1',
        public ?string $unitCost = null,
        public ?int $batchId = null,
        public ?int $sourceLineId = null,
        public ?int $counterpartWarehouseId = null,
        public ?int $inheritCostFromIndex = null,
    ) {}
}
