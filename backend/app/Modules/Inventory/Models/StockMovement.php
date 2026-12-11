<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only inventory ledger row (updates/deletes blocked here and by DB triggers).
 *
 * @property MovementType $movement_type
 * @property string $quantity
 * @property string $entered_quantity
 * @property string $conversion_factor
 * @property string $unit_cost
 * @property string $total_cost
 * @property string $bucket_quantity_after
 * @property string $valuation_quantity_after
 * @property string $valuation_value_after
 * @property Carbon $movement_date
 */
class StockMovement extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'movement_type' => MovementType::class,
            'quantity' => 'decimal:4',
            'entered_quantity' => 'decimal:4',
            'conversion_factor' => 'decimal:8',
            'unit_cost' => 'decimal:6',
            'total_cost' => 'decimal:4',
            'bucket_quantity_after' => 'decimal:4',
            'valuation_quantity_after' => 'decimal:4',
            'valuation_value_after' => 'decimal:4',
            'movement_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock movements are immutable.'));
        static::deleting(fn () => throw new LogicException('Stock movements are immutable.'));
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
}
