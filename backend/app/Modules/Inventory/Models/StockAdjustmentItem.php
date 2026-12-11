<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Products\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $quantity
 * @property string $conversion_factor
 * @property string $base_quantity
 * @property string $unit_cost
 * @property string $total_cost
 */
class StockAdjustmentItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'conversion_factor' => 'decimal:8', 'base_quantity' => 'decimal:4',
            'unit_cost' => 'decimal:6', 'total_cost' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
