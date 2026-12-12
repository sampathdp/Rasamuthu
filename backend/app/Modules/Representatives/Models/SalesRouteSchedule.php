<?php

namespace App\Modules\Representatives\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Vehicles\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Representative X (with vehicle Y) works route R every <weekday>" for an effective period.
 * day_of_week is ISO-8601: 1 = Monday ... 7 = Sunday. An ended schedule keeps its row.
 *
 * @property int $id
 * @property string $ulid
 * @property int $sales_route_id
 * @property int $day_of_week
 * @property int $sales_representative_id
 * @property int|null $vehicle_id
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string|null $notes
 * @property Carbon|null $ended_at
 */
class SalesRouteSchedule extends Model
{
    use HasPublicUlid, HasUserStamps;

    public const DAY_NAMES = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date', 'ended_at' => 'datetime', 'day_of_week' => 'integer'];
    }

    /**
     * Schedules in force on the given date (inclusive bounds).
     *
     * @param  Builder<SalesRouteSchedule>  $query
     */
    public function scopeEffectiveOn(Builder $query, string $date): void
    {
        $query->where('effective_from', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date));
    }

    /**
     * Schedules whose effective period overlaps [from, to] (to = null means open-ended).
     *
     * @param  Builder<SalesRouteSchedule>  $query
     */
    public function scopeOverlapping(Builder $query, string $from, ?string $to): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from));
        if ($to !== null) {
            $query->where('effective_from', '<=', $to);
        }
    }

    /** @return BelongsTo<SalesRoute, $this> */
    public function salesRoute(): BelongsTo
    {
        return $this->belongsTo(SalesRoute::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
