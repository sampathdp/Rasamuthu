<?php

namespace App\Modules\Sales\Models;

use App\Modules\Products\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $quantity
 * @property string $base_quantity
 * @property string $unit_price
 * @property string $net_amount
 * @property string $tax_amount
 * @property string $line_total
 * @property string $unit_cost
 * @property string $stock_condition
 */
class SalesReturnItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'conversion_factor' => 'decimal:8', 'base_quantity' => 'decimal:4',
            'unit_price' => 'decimal:4', 'net_amount' => 'decimal:2', 'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2', 'unit_cost' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
