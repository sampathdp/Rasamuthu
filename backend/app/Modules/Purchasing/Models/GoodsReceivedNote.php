<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Goods received note: stock received from a supplier into a warehouse. Posting adds stock
 * at the received cost and credits goods-received-not-invoiced until the purchase invoice
 * arrives.
 *
 * @property string $grn_number
 * @property Carbon $received_date
 * @property StockDocumentStatus $status
 * @property string $total_cost
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 */
class GoodsReceivedNote extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'goods_received_note';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'received_date' => 'date',
            'status' => StockDocumentStatus::class,
            'total_cost' => 'decimal:4',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<GoodsReceivedNoteItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceivedNoteItem::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
