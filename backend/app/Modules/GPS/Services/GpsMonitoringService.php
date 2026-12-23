<?php

namespace App\Modules\GPS\Services;

use App\Modules\Core\Support\BusinessClock;
use App\Modules\GPS\MapMatching\MapMatcher;
use App\Modules\GPS\Models\GpsRouteLink;
use App\Modules\GPS\Models\GpsRouteMatch;
use App\Modules\Representatives\Http\Resources\RouteCustomerResource;
use App\Modules\Representatives\Models\CustomerRouteAssignment;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRouteSchedule;
use Carbon\CarbonImmutable;
use stdClass;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the ERP GPS monitoring screens.
 *
 * Points come only from gps_locations, i.e. what representatives' devices recorded and uploaded
 * through mobile sync (default interval about 60 s, uploaded in batches). Nothing is
 * interpolated or invented: gaps are reported as gaps. The mobile ingestion does not stamp
 * a session on points, so the route filter works through the visiting-day schedules
 * (who was planned on which route that weekday).
 *
 * "Planned route" = the scheduled route and its ordered customer list. Customer coordinates are
 * out of scope, so the planned route is a list, never map pins.
 */
class GpsMonitoringService
{
    public const MAX_POINTS = 20000;

    public function __construct(private readonly MapMatcher $matcher) {}

    /**
     * Latest reported location per active representative.
     *
     * @param  array{branch_id?: int|null, sales_representative_id?: int|null, sales_route_id?: int|null, stale_minutes?: int|null}  $filters
     * @return list<array<string, mixed>>
     */
    public function latest(array $filters): array
    {
        $today = $this->today();
        $weekday = CarbonImmutable::parse($today)->dayOfWeekIso;
        $staleMinutes = $filters['stale_minutes'] ?? 15;

        $schedules = SalesRouteSchedule::query()->with(['salesRoute'])
            ->effectiveOn($today)->where('day_of_week', $weekday)->get()->keyBy('sales_representative_id');

        $representatives = SalesRepresentative::query()
            ->where('status', 'active')
            ->when($filters['branch_id'] ?? null, fn ($q, int $id) => $q->where('branch_id', $id))
            ->when($filters['sales_representative_id'] ?? null, fn ($q, int $id) => $q->whereKey($id))
            ->when($filters['sales_route_id'] ?? null, fn ($q, int $id) => $q->whereIn('id', $schedules->where('sales_route_id', $id)->keys()))
            ->orderBy('code')->get();

        $latest = $this->latestPoints($representatives->pluck('id'));
        $now = CarbonImmutable::now();
        $dayOff = DB::table('sales_representative_days_off')->where('off_date', $today)->pluck('sales_representative_id')->flip();

        return $representatives->map(function (SalesRepresentative $representative) use ($latest, $schedules, $now, $staleMinutes, $dayOff): array {
            $point = $latest->get($representative->id);
            $schedule = $schedules->get($representative->id);
            $recordedAt = $point !== null ? CarbonImmutable::parse($point->recorded_at, 'UTC') : null;

            return [
                'sales_representative' => ['id' => $representative->ulid, 'code' => $representative->code, 'name' => $representative->name],
                'todays_route' => $schedule?->salesRoute === null ? null : ['id' => $schedule->salesRoute->ulid, 'code' => $schedule->salesRoute->code, 'name' => $schedule->salesRoute->name],
                'latest_point' => $point === null ? null : $this->presentPoint($point),
                'last_received_at' => $point === null ? null : CarbonImmutable::parse($point->received_at, 'UTC')->toIso8601ZuluString(),
                'minutes_since_last_point' => $recordedAt === null ? null : (int) floor($recordedAt->diffInMinutes($now, true)),
                'tracking_status' => $dayOff->has($representative->id) ? 'day_off' : ($recordedAt === null ? 'no_data' : ($recordedAt->diffInMinutes($now, true) <= $staleMinutes ? 'reporting' : 'stale')),
            ];
        })->values()->all();
    }

    /**
     * GPS history of one representative for one business day (Asia/Colombo), with the planned
     * route for that day.
     *
     * @return array<string, mixed>
     */
    public function history(SalesRepresentative $representative, string $date, int $gapMinutes = 5): array
    {
        $start = CarbonImmutable::parse($date, BusinessClock::timezone())->startOfDay();
        $end = $start->addDay();

        $points = DB::table('gps_locations')
            ->where('sales_representative_id', $representative->id)
            ->where('recorded_at', '>=', $start->utc())
            ->where('recorded_at', '<', $end->utc())
            ->orderBy('recorded_at')->orderBy('id')
            ->limit(self::MAX_POINTS + 1)
            ->get(['latitude', 'longitude', 'accuracy_meters', 'speed_mps', 'heading_degrees', 'event_type', 'recorded_at', 'received_at']);

        $truncated = $points->count() > self::MAX_POINTS;
        $points = $points->take(self::MAX_POINTS)->values();

        $presented = $points->map(fn (object $point): array => $this->presentPoint($point))->all();

        return [
            'date' => $date,
            'timezone' => BusinessClock::timezone(),
            'sales_representative' => ['id' => $representative->ulid, 'code' => $representative->code, 'name' => $representative->name],
            'summary' => $this->summarise($points, $gapMinutes) + ['truncated' => $truncated],
            'points' => $presented,
            'matched_route' => $this->matchedRoute($representative->id, $start, $end),
            'planned' => $this->planned($representative, $start, $end),
        ];
    }

    /**
     * Road-matched geometry overlapping the business day. Segments with status "unmatched" carry
     * no geometry. "links" are estimated road routes between two consecutive points that no match
     * covers. Where neither exists, draw the raw points. Derived data only; points are the record.
     *
     * @return array<string, mixed>
     */
    public function matchedRoute(int $representativeId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = GpsRouteMatch::query()->where('sales_representative_id', $representativeId)
            ->where('started_at', '<', $end->utc())->where('ended_at', '>=', $start->utc())
            ->orderBy('started_at')->get();

        $totalPoints = DB::table('gps_locations')->where('sales_representative_id', $representativeId)
            ->where('recorded_at', '>=', $start->utc())->where('recorded_at', '<', $end->utc())->count();
        $covered = (int) $rows->sum('point_count');
        $links = GpsRouteLink::query()->where('sales_representative_id', $representativeId)->whereNotNull('geometry')
            ->where('started_at', '>=', $start->utc())->where('started_at', '<', $end->utc())
            ->orderBy('started_at')->get();

        return [
            'configured' => $this->matcher->name() !== 'none',
            'provider' => $rows->first()?->provider,
            'matched_segments' => $rows->where('status', 'matched')->count(),
            'unmatched_segments' => $rows->where('status', 'unmatched')->count(),
            'points_not_yet_processed' => max(0, $totalPoints - $covered),
            'segments' => $rows->map(fn (GpsRouteMatch $m): array => [
                'started_at' => $m->started_at->toIso8601ZuluString(),
                'ended_at' => $m->ended_at->toIso8601ZuluString(),
                'status' => $m->status,
                'reason' => $m->reason,
                'confidence' => $m->confidence === null ? null : (float) $m->confidence,
                'point_count' => $m->point_count,
                'parts' => $m->geometry ?? [],
            ])->values()->all(),
            'links' => $links->map(fn (GpsRouteLink $l): array => [
                'started_at' => $l->started_at->toIso8601ZuluString(),
                'ended_at' => $l->ended_at->toIso8601ZuluString(),
                'distance_meters' => $l->distance_meters,
                'line' => $l->geometry ?? [],
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $points
     * @return array<string, mixed>
     */
    private function summarise(Collection $points, int $gapMinutes): array
    {
        $gaps = [];
        $distance = 0.0;
        $accuracies = [];
        $previous = null;
        foreach ($points as $point) {
            if ($point->accuracy_meters !== null) {
                $accuracies[] = (float) $point->accuracy_meters;
            }
            if ($previous !== null) {
                $from = CarbonImmutable::parse($previous->recorded_at, 'UTC');
                $to = CarbonImmutable::parse($point->recorded_at, 'UTC');
                $minutes = $from->diffInMinutes($to, true);
                if ($minutes > $gapMinutes) {
                    $gaps[] = ['from' => $from->toIso8601ZuluString(), 'to' => $to->toIso8601ZuluString(), 'minutes' => (int) round($minutes)];
                }
                $distance += $this->haversineKm((float) $previous->latitude, (float) $previous->longitude, (float) $point->latitude, (float) $point->longitude);
            }
            $previous = $point;
        }

        $first = $points->first();
        $last = $points->last();

        return [
            'point_count' => $points->count(),
            'first_recorded_at' => $first === null ? null : CarbonImmutable::parse($first->recorded_at, 'UTC')->toIso8601ZuluString(),
            'last_recorded_at' => $last === null ? null : CarbonImmutable::parse($last->recorded_at, 'UTC')->toIso8601ZuluString(),
            'distance_km' => round($distance, 2),
            'average_accuracy_meters' => $accuracies === [] ? null : round(array_sum($accuracies) / count($accuracies), 1),
            'gap_threshold_minutes' => $gapMinutes,
            'gaps' => $gaps,
        ];
    }

    /**
     * Schedule(s) of the representative on that weekday, with the customers that were on the
     * route that day, in visit order.
     *
     * @return list<array<string, mixed>>
     */
    private function planned(SalesRepresentative $representative, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $date = $start->toDateString();

        return SalesRouteSchedule::query()->with(['salesRoute'])
            ->where('sales_representative_id', $representative->id)
            ->where('day_of_week', $start->dayOfWeekIso)
            ->effectiveOn($date)
            ->get()
            ->map(function (SalesRouteSchedule $schedule) use ($start, $end): array {
                $customers = CustomerRouteAssignment::query()->with('customer.addresses')
                    ->where('sales_route_id', $schedule->sales_route_id)
                    ->where('assigned_from', '<', $end->utc())
                    ->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', '>', $start->utc()))
                    ->orderBy('visit_sequence')->get()
                    ->map(fn (CustomerRouteAssignment $assignment): array => ['visit_sequence' => $assignment->visit_sequence]
                        + RouteCustomerResource::customerSummary($assignment->customer))
                    ->all();

                return [
                    'sales_route' => ['id' => $schedule->salesRoute->ulid, 'code' => $schedule->salesRoute->code, 'name' => $schedule->salesRoute->name, 'area' => $schedule->salesRoute->area],
                    'customers' => $customers,
                ];
            })->values()->all();
    }

    /**
     * @param  Collection<int, int>  $representativeIds
     * @return Collection<int|string, stdClass>
     */
    private function latestPoints(Collection $representativeIds): Collection
    {
        if ($representativeIds->isEmpty()) {
            return collect();
        }

        $latestTimes = DB::table('gps_locations')
            ->whereIn('sales_representative_id', $representativeIds)
            ->groupBy('sales_representative_id')
            ->select(['sales_representative_id', DB::raw('MAX(recorded_at) AS max_recorded_at')]);

        return DB::table('gps_locations as g')
            ->joinSub($latestTimes, 'l', fn ($join) => $join->on('l.sales_representative_id', '=', 'g.sales_representative_id')
                ->on('l.max_recorded_at', '=', 'g.recorded_at'))
            ->orderByDesc('g.id')
            ->get(['g.sales_representative_id', 'g.latitude', 'g.longitude', 'g.accuracy_meters', 'g.speed_mps', 'g.heading_degrees', 'g.event_type', 'g.recorded_at', 'g.received_at'])
            ->unique('sales_representative_id')
            ->keyBy('sales_representative_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPoint(object $point): array
    {
        return [
            'latitude' => (string) $point->latitude,
            'longitude' => (string) $point->longitude,
            'accuracy_meters' => $point->accuracy_meters === null ? null : (string) $point->accuracy_meters,
            'speed_mps' => $point->speed_mps === null ? null : (string) $point->speed_mps,
            'heading_degrees' => $point->heading_degrees,
            'event_type' => $point->event_type,
            'recorded_at' => CarbonImmutable::parse($point->recorded_at, 'UTC')->toIso8601ZuluString(),
            'received_at' => CarbonImmutable::parse($point->received_at, 'UTC')->toIso8601ZuluString(),
        ];
    }

    private function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $radius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return $radius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function today(): string
    {
        return CarbonImmutable::now(BusinessClock::timezone())->toDateString();
    }
}
