<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Vehicles\Models\Vehicle;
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
 * @property Carbon|null $confirmed_at
 * @property string|null $loading_sheet_number
 * @property string|null $confirmation_status
 * @property string $transfer_type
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
            'confirmed_at' => 'datetime',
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

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }

    /** @return BelongsTo<User, $this> */
    public function postedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }
}
