<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Quantity, FIFO value and average cost per (product, warehouse).
 *
 * @property string $quantity
 * @property string $total_value
 * @property string $average_unit_cost
 */
class InventoryValuation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'total_value' => 'decimal:4', 'average_unit_cost' => 'decimal:6'];
    }
}
