<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property int $warehouse_id
 * @property int|null $batch_id
 * @property string|null $batch_reference
 * @property Carbon $layer_date
 * @property string $unit_cost
 * @property string $remaining_quantity
 * @property string $remaining_value
 */
class StockLayer extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['layer_date' => 'date', 'unit_cost' => 'decimal:6', 'remaining_quantity' => 'decimal:4', 'remaining_value' => 'decimal:4'];
    }
}
