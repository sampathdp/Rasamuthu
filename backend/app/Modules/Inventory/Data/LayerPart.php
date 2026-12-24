<?php

namespace App\Modules\Inventory\Data;

use App\Modules\Inventory\Models\StockLayer;
use App\Modules\Inventory\Models\StockLayerEntry;
use Brick\Math\BigDecimal;

/**
 * One layer's share of a movement, worked out before the movement is written. Quantity and value
 * are signed like the movement's. A layer that does not exist yet is created with the movement.
 */
final readonly class LayerPart
{
    /**
     * @param  list<array{price_list_id: int, unit_id: int, price: string}>  $prices  prices of a new layer
     */
    public function __construct(
        public StockLayer $layer,
        public BigDecimal $quantity,
        public BigDecimal $value,
        public array $prices = [],
        public ?StockLayerEntry $returnOf = null,
    ) {}
}
