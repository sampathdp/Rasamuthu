<?php

namespace App\Modules\Vehicles\Models;

use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRoute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One period during which a vehicle was assigned to a representative (history; the open
 * assignment has assigned_to = null).
 *
 * @property Carbon $assigned_from
 * @property Carbon|null $assigned_to
 */
class VehicleAssignment extends Model
{
    use HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['assigned_from' => 'datetime', 'assigned_to' => 'datetime'];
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

    /** @return BelongsTo<SalesRoute, $this> */
    public function salesRoute(): BelongsTo
    {
        return $this->belongsTo(SalesRoute::class);
    }
}
