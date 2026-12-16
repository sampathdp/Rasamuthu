<?php

namespace App\Modules\Production\Models;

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
 * Production entry: finished or semi-finished goods made and received into a warehouse.
 * Posting adds stock at the entered cost and debits inventory against work in progress.
 *
 * @property string $entry_number
 * @property Carbon $production_date
 * @property StockDocumentStatus $status
 * @property string $total_cost
 * @property Carbon|null $posted_at
 */
class ProductionEntry extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'production_entry';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'production_date' => 'date',
            'status' => StockDocumentStatus::class,
            'total_cost' => 'decimal:4',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<ProductionEntryItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ProductionEntryItem::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
