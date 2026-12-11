<?php

namespace App\Modules\Vehicles\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Warehouses\Models\Warehouse;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $deleted_at
 * @property string $status
 * @property Carbon|null $revenue_licence_expiry
 * @property Carbon|null $insurance_expiry
 * @property Carbon|null $emission_test_expiry
 * @property string|null $load_capacity_kg
 */
#[UseFactory(VehicleFactory::class)]
class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory, HasPublicUlid, HasUserStamps, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'revenue_licence_expiry' => 'date',
            'insurance_expiry' => 'date',
            'emission_test_expiry' => 'date',
            'load_capacity_kg' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<VehicleAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(VehicleAssignment::class);
    }

    /** @return HasOne<VehicleAssignment, $this> */
    public function currentAssignment(): HasOne
    {
        return $this->hasOne(VehicleAssignment::class)->whereNull('assigned_to')->latestOfMany('assigned_from');
    }

    /** @return HasOne<Warehouse, $this> */
    public function warehouse(): HasOne
    {
        return $this->hasOne(Warehouse::class);
    }
}
