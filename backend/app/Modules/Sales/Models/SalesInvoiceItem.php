<?php

namespace App\Modules\Sales\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $quantity
 * @property string $conversion_factor
 * @property string $base_quantity
 * @property string $unit_price
 * @property string $gross_amount
 * @property string $discount_percent
 * @property string $discount_amount
 * @property string $net_amount
 * @property string $tax_amount
 * @property string $line_total
 * @property bool $is_free_issue
 * @property string $unit_cost
 * @property string $cost_amount
 * @property string $returned_base_quantity
 */
class SalesInvoiceItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'conversion_factor' => 'decimal:8', 'base_quantity' => 'decimal:4',
            'unit_price' => 'decimal:4', 'gross_amount' => 'decimal:2', 'discount_percent' => 'decimal:4',
            'discount_amount' => 'decimal:2', 'net_amount' => 'decimal:2', 'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2', 'is_free_issue' => 'boolean', 'unit_cost' => 'decimal:6',
            'cost_amount' => 'decimal:2', 'returned_base_quantity' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id');
    }

    /** @return HasMany<SalesInvoiceItemTax, $this> */
    public function taxes(): HasMany
    {
        return $this->hasMany(SalesInvoiceItemTax::class);
    }
}
