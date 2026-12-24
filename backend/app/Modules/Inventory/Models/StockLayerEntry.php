<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $stock_layer_id
 * @property string $quantity
 * @property string $value
 * @property string $returned_quantity
 * @property string $returned_value
 */
class StockLayerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'value' => 'decimal:4', 'returned_quantity' => 'decimal:4', 'returned_value' => 'decimal:4'];
    }
}
