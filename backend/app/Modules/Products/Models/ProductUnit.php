<?php

namespace App\Modules\Products\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Product-specific unit conversion, e.g. 1 BOX = 24 PKT, or 1 KG = 1000 G for a bulk item.
 *
 * @property string $factor_to_base
 * @property bool $is_sales_unit
 * @property bool $is_purchase_unit
 */
class ProductUnit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['factor_to_base' => 'decimal:8', 'is_sales_unit' => 'boolean', 'is_purchase_unit' => 'boolean'];
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id');
    }
}
