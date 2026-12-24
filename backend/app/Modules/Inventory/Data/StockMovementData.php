<?php

namespace App\Modules\Inventory\Data;

use App\Modules\Inventory\Enums\MovementType;

/**
 * A requested stock change in the product's BASE unit. Positive quantity = into the bucket,
 * negative = out of it. unitCost is required for priced receipts (purchases, opening stock);
 * when null a receipt takes the average cost held, and an issue is costed from the FIFO layers.
 * inheritCostFromIndex points to an earlier movement in the same batch whose total cost this
 * inbound movement takes over exactly (used by transfers so value moves without rounding).
 * batchReference and salePrices are kept on the layer a receipt creates; returnOfMovementId names
 * the sale movement whose layers returned goods go back into.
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
        public ?string $batchReference = null,
        /** @var list<array{price_list_id: int, unit_id: int, price: string}> */
        public array $salePrices = [],
        public ?int $returnOfMovementId = null,
    ) {}
}
