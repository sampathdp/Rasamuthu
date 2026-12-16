<?php

namespace App\Modules\Warehouses\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Warehouses\Enums\WarehouseType;
use Database\Factories\WarehouseFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $deleted_at
 * @property WarehouseType $warehouse_type
 * @property bool $allow_negative_stock
 * @property bool $is_sellable_stock
 * @property bool $is_active
 */
#[UseFactory(WarehouseFactory::class)]
class Warehouse extends Model
{
    use BelongsToBranch;

    /** @use HasFactory<WarehouseFactory> */
    use HasFactory, HasPublicUlid, HasUserStamps, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'warehouse_type' => WarehouseType::class,
            'allow_negative_stock' => 'boolean',
            'is_sellable_stock' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Warehouse $warehouse): void {
            $warehouse->locations()->create(['code' => 'MAIN', 'name' => 'Main location', 'is_default' => true]);
        });
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function inventoryAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'inventory_account_id');
    }

    /** @return HasMany<WarehouseLocation, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(WarehouseLocation::class);
    }

    public function defaultLocationId(): int
    {
        return (int) $this->locations()->where('is_default', true)->value('id');
    }
}
