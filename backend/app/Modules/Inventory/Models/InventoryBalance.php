<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quantity projection per (product, warehouse, location, batch). Maintained only by
 * InventoryLedgerService in the same transaction as the stock movement.
 *
 * @property string $quantity_on_hand
 * @property string $quantity_reserved
 */
class InventoryBalance extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity_on_hand' => 'decimal:4', 'quantity_reserved' => 'decimal:4'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<WarehouseLocation, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class);
    }
}
