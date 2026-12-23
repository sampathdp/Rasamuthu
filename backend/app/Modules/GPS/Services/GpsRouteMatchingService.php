<?php

namespace App\Modules\GPS\Services;

use App\Modules\Core\Support\BusinessClock;
use App\Modules\GPS\MapMatching\MapMatcher;
use App\Modules\GPS\MapMatching\MapMatchingUnavailable;
use App\Modules\GPS\Models\GpsRouteLink;
use App\Modules\GPS\Models\GpsRouteMatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Builds road-matched geometry for recorded GPS points, separately from point ingestion.
 *
 * - gps_locations is never touched; matches are derived rows that can be deleted and rebuilt.
 * - Points are split into stretches at time gaps (gap_seconds) and at max_points_per_request.
 * - Only closed stretches are matched: followed by a gap, a full chunk, or older than
 *   settle_seconds. A stretch is matched once; it is rematched only when late-uploaded points
 *   change its point count.
 * - Low confidence or low coverage is stored as "unmatched" with no geometry: viewers then use
 *   the raw GPS line.
 * - Consecutive points that no confident match covers (tracking gaps, sparse points) get an
 *   estimated road route in gps_route_links, kept apart from matches because the actual road is
 *   not known. Implausible routes are stored without geometry.
 * - If the provider is down the run stops without writing; the next scheduled run retries.
 */
class GpsRouteMatchingService
{
    public function __construct(private readonly MapMatcher $matcher) {}

    /**
     * @return array{matched: int, unmatched: int, stale_removed: int, links: int, provider_unavailable: bool}
     */
    public function run(CarbonImmutable $from, ?int $salesRepresentativeId = null): array
    {
        $result = ['matched' => 0, 'unmatched' => 0, 'stale_removed' => 0, 'links' => 0, 'provider_unavailable' => false];

        $representativeIds = $salesRepresentativeId !== null
            ? collect([$salesRepresentativeId])
            : DB::table('gps_locations')->where('recorded_at', '>=', $from)->whereNotNull('sales_representative_id')->distinct()->pluck('sales_representative_id');

        foreach ($representativeIds as $id) {
            try {
                $repFrom = $this->wholeStretchStart((int) $id, $from);
                foreach ($this->matchRepresentative((int) $id, $repFrom) as $key => $count) {
                    $result[$key] += $count;
                }
                $result['links'] += $this->linkRepresentative((int) $id, $repFrom);
            } catch (MapMatchingUnavailable) {
                $result['provider_unavailable'] = true;
                break;
            }
        }

        return $result;
    }

    /**
     * The look-back moves forward with the clock. Move it back to the start of a stored stretch it
     * cuts through; otherwise that stretch looks changed and is rebuilt shorter on every run.
     */
    private function wholeStretchStart(int $representativeId, CarbonImmutable $from): CarbonImmutable
    {
        $cut = GpsRouteMatch::query()->where('sales_representative_id', $representativeId)
            ->where('started_at', '<', $from)->where('ended_at', '>=', $from)->orderBy('started_at')->first();

        return $cut === null ? $from : CarbonImmutable::instance($cut->started_at);
    }

    /**
     * Stores an estimated road route for each pair of consecutive processed points that are not
     * inside one matched stretch. Links whose points are no longer consecutive are removed.
     */
    private function linkRepresentative(int $representativeId, CarbonImmutable $from): int
    {
        $points = DB::table('gps_locations')
            ->where('sales_representative_id', $representativeId)->where('recorded_at', '>=', $from)
            ->orderBy('recorded_at')->orderBy('id')
            ->get(['latitude', 'longitude', 'recorded_at'])->unique('recorded_at')->values();
        $stretches = GpsRouteMatch::query()->where('sales_representative_id', $representativeId)
            ->where('ended_at', '>=', $from)->orderBy('started_at')->get(['id', 'started_at', 'ended_at', 'status'])
            ->map(fn (GpsRouteMatch $m): array => ['id' => $m->id, 'from' => $m->started_at->utc()->toDateTimeString(), 'to' => $m->ended_at->utc()->toDateTimeString(), 'matched' => $m->status === 'matched'])
            ->all();

        $wanted = [];
        $previous = null;
        $previousStretch = null;
        $i = 0;
        foreach ($points as $point) {
            while (isset($stretches[$i]) && $stretches[$i]['to'] < $point->recorded_at) {
                $i++;
            }
            $stretch = isset($stretches[$i]) && $stretches[$i]['from'] <= $point->recorded_at ? $stretches[$i] : null;
            if ($previous !== null && $previousStretch !== null && $stretch !== null
                && ! ($stretch['matched'] && $stretch['id'] === $previousStretch['id'])
                && $this->sameBusinessDay($previous->recorded_at, $point->recorded_at)
                && $this->distanceMeters($previous, $point) >= (float) config('erp.gps.matching.link_min_meters')) {
                $wanted[$previous->recorded_at.'|'.$point->recorded_at] = [$previous, $point];
            }
            $previous = $point;
            $previousStretch = $stretch;
        }

        foreach (GpsRouteLink::query()->where('sales_representative_id', $representativeId)->where('started_at', '>=', $from)->get(['id', 'started_at', 'ended_at']) as $link) {
            $key = $link->started_at->utc()->toDateTimeString().'|'.$link->ended_at->utc()->toDateTimeString();
            if (isset($wanted[$key])) {
                unset($wanted[$key]);
            } else {
                $link->delete();
            }
        }

        $created = 0;
        foreach ($wanted as [$a, $b]) {
            $created += $this->storeLink($representativeId, $a, $b) ? 1 : 0;
        }

        return $created;
    }

    private function storeLink(int $representativeId, stdClass $a, stdClass $b): bool
    {
        $route = $this->matcher->route(
            ['lat' => (float) $a->latitude, 'lng' => (float) $a->longitude],
            ['lat' => (float) $b->latitude, 'lng' => (float) $b->longitude],
        );
        $seconds = max(1.0, CarbonImmutable::parse($a->recorded_at, 'UTC')->diffInSeconds(CarbonImmutable::parse($b->recorded_at, 'UTC'), true));

        // A long way round for a short hop, or an impossible speed, means a bad fix rather than a trip.
        $reason = match (true) {
            $route === null => 'no_route',
            $route->distanceMeters > 1000 + 5 * $this->distanceMeters($a, $b) => 'detour',
            $route->distanceMeters / $seconds * 3.6 > (float) config('erp.gps.matching.link_max_kmh') => 'too_fast',
            default => null,
        };

        GpsRouteLink::query()->create([
            'sales_representative_id' => $representativeId,
            'started_at' => $a->recorded_at,
            'ended_at' => $b->recorded_at,
            'provider' => $this->matcher->name(),
            'distance_meters' => $route === null ? null : (int) round($route->distanceMeters),
            'reason' => $reason,
            'geometry' => $reason === null ? $route->line : null,
            'routed_at' => now(),
        ]);

        return $reason === null;
    }

    private function sameBusinessDay(string $a, string $b): bool
    {
        $timezone = BusinessClock::timezone();

        return CarbonImmutable::parse($a, 'UTC')->setTimezone($timezone)->isSameDay(CarbonImmutable::parse($b, 'UTC')->setTimezone($timezone));
    }

    private function distanceMeters(stdClass $a, stdClass $b): float
    {
        $lat1 = deg2rad((float) $a->latitude);
        $lat2 = deg2rad((float) $b->latitude);
        $h = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(deg2rad((float) $b->longitude - (float) $a->longitude) / 2) ** 2;

        return 2 * 6371000.0 * asin(min(1.0, sqrt($h)));
    }

    /**
     * @return array{matched: int, unmatched: int, stale_removed: int}
     */
    private function matchRepresentative(int $representativeId, CarbonImmutable $from): array
    {
        $out = ['matched' => 0, 'unmatched' => 0, 'stale_removed' => 0];

        /** @var Collection<int, stdClass> $points */
        $points = DB::table('gps_locations')
            ->where('sales_representative_id', $representativeId)
            ->where('recorded_at', '>=', $from)
            ->orderBy('recorded_at')->orderBy('id')
            ->get(['id', 'latitude', 'longitude', 'accuracy_meters', 'recorded_at']);

        $existing = GpsRouteMatch::query()->where('sales_representative_id', $representativeId)->where('ended_at', '>=', $from)->get();
        foreach ($existing as $match) {
            $count = $points->filter(fn (stdClass $p): bool => $p->recorded_at >= $match->started_at->utc()->toDateTimeString() && $p->recorded_at <= $match->ended_at->utc()->toDateTimeString())->count();
            if ($count !== $match->point_count) {
                $match->delete();
                $out['stale_removed']++;
            }
        }
        $kept = GpsRouteMatch::query()->where('sales_representative_id', $representativeId)->where('ended_at', '>=', $from)->get();

        $free = $points->reject(fn (stdClass $p): bool => $kept->contains(fn (GpsRouteMatch $m): bool => $p->recorded_at >= $m->started_at->utc()->toDateTimeString() && $p->recorded_at <= $m->ended_at->utc()->toDateTimeString()));

        $now = CarbonImmutable::now('UTC');
        $settle = (int) config('erp.gps.matching.settle_seconds');
        foreach ($this->segments($free) as [$segment, $closedByGapOrSize]) {
            $last = CarbonImmutable::parse($segment[count($segment) - 1]->recorded_at, 'UTC');
            if (! $closedByGapOrSize && $last->diffInSeconds($now, true) < $settle) {
                continue;
            }
            $this->store($representativeId, $segment) === 'matched' ? $out['matched']++ : $out['unmatched']++;
        }

        return $out;
    }

    /**
     * @param  Collection<int, stdClass>  $points
     * @return list<array{0: list<stdClass>, 1: bool}> stretch and whether it is closed by a gap or by size
     */
    private function segments(Collection $points): array
    {
        $gap = (int) config('erp.gps.matching.gap_seconds');
        $max = max(2, (int) config('erp.gps.matching.max_points_per_request'));
        $segments = [];
        $current = [];
        $previousAt = null;
        foreach ($points as $point) {
            $at = CarbonImmutable::parse($point->recorded_at, 'UTC');
            if ($previousAt !== null && $previousAt->diffInSeconds($at, true) > $gap) {
                $segments[] = [$current, true];
                $current = [];
            }
            $current[] = $point;
            $previousAt = $at;
            if (count($current) >= $max) {
                $segments[] = [$current, true];
                $current = [];
            }
        }
        if ($current !== []) {
            $segments[] = [$current, false];
        }

        return $segments;
    }

    /**
     * @param  list<stdClass>  $segment
     */
    private function store(int $representativeId, array $segment): string
    {
        $base = [
            'sales_representative_id' => $representativeId,
            'started_at' => $segment[0]->recorded_at,
            'ended_at' => $segment[count($segment) - 1]->recorded_at,
            'point_count' => count($segment),
            'provider' => $this->matcher->name(),
            'matched_at' => now(),
        ];

        $input = [];
        $lastTimestamp = null;
        foreach ($segment as $p) {
            $timestamp = CarbonImmutable::parse($p->recorded_at, 'UTC')->getTimestamp();
            if ($lastTimestamp !== null && $timestamp <= $lastTimestamp) {
                continue; // the matcher needs strictly increasing times
            }
            $lastTimestamp = $timestamp;
            $input[] = ['lat' => (float) $p->latitude, 'lng' => (float) $p->longitude, 'accuracy' => $p->accuracy_meters === null ? null : (float) $p->accuracy_meters, 'timestamp' => $timestamp];
        }

        if (count($input) < 2) {
            GpsRouteMatch::query()->create($base + ['status' => 'unmatched', 'reason' => 'too_few_points']);

            return 'unmatched';
        }

        $path = $this->matcher->match($input);
        $coverage = count($input) === 0 ? 0.0 : $path->matchedPoints / count($input);
        $minConfidence = (float) config('erp.gps.matching.min_confidence');
        $minCoverage = (float) config('erp.gps.matching.min_coverage');

        $reason = match (true) {
            $path->parts === [] => 'no_match',
            ($path->confidence ?? 0.0) < $minConfidence => 'low_confidence',
            $coverage < $minCoverage => 'low_coverage',
            default => null,
        };

        if ($reason !== null) {
            GpsRouteMatch::query()->create($base + ['status' => 'unmatched', 'reason' => $reason, 'confidence' => $path->confidence, 'matched_point_count' => $path->matchedPoints]);

            return 'unmatched';
        }

        GpsRouteMatch::query()->create($base + [
            'status' => 'matched', 'confidence' => $path->confidence, 'matched_point_count' => $path->matchedPoints,
            'geometry' => $path->parts,
        ]);

        return 'matched';
    }
}
