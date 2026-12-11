<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Stock transfer between warehouses. transfer_type "vehicle_load"/"vehicle_unload" records
 * vehicle stock allocations (vehicles are warehouses of type "vehicle").
 *
 * @property Carbon $transfer_date
 * @property StockDocumentStatus $status
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 */
class StockTransfer extends Model
{
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'stock_transfer';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'transfer_date' => 'date',
            'status' => StockDocumentStatus::class,
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<StockTransferItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }
}
