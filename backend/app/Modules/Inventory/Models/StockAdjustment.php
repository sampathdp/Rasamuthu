<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $adjustment_date
 * @property StockDocumentStatus $status
 * @property string $total_value
 * @property Carbon|null $approved_at
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 */
class StockAdjustment extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'stock_adjustment';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'adjustment_date' => 'date',
            'status' => StockDocumentStatus::class,
            'total_value' => 'decimal:4',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<StockAdjustmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<StockAdjustmentReason, $this> */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentReason::class, 'stock_adjustment_reason_id');
    }
}
