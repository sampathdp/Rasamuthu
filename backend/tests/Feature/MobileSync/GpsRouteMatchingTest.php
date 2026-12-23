<?php

namespace Tests\Feature\MobileSync;

use App\Modules\GPS\MapMatching\MapMatcher;
use App\Modules\GPS\MapMatching\MatchedPath;
use App\Modules\GPS\MapMatching\OsrmMapMatcher;
use App\Modules\GPS\MapMatching\MapMatchingUnavailable;
use App\Modules\GPS\Services\GpsRouteMatchingService;
use App\Modules\Representatives\Models\SalesRepresentative;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class GpsRouteMatchingTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private int $deviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        config(['erp.gps.matching.provider' => 'osrm', 'erp.gps.matching.base_url' => 'http://osrm.test', 'erp.gps.matching.settle_seconds' => 600]);
        $this->app->forgetInstance(MapMatcher::class);
        $this->deviceId = (int) DB::table('mobile_devices')->insertGetId([
            'ulid' => (string) Str::ulid(), 'device_identifier' => 'dev-'.Str::random(8), 'platform' => 'android',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<array{0: string, 1: float, 2: float}>  $points
     */
    private function points(SalesRepresentative $representative, array $points): void
    {
        foreach ($points as [$at, $lat, $lng]) {
            DB::table('gps_locations')->insert([
                'mobile_device_id' => $this->deviceId, 'sales_representative_id' => $representative->id,
                'client_point_id' => (string) Str::ulid(), 'latitude' => $lat, 'longitude' => $lng,
                'accuracy_meters' => 10, 'event_type' => 'track', 'recorded_at' => $at, 'received_at' => $at,
            ]);
        }
    }

    private function matchRoutes(?CarbonImmutable $from = null): array
    {
        return app(GpsRouteMatchingService::class)->run($from ?? CarbonImmutable::parse('2026-12-01', 'UTC'));
    }

    /** @return list<array{0: string, 1: float, 2: float}> */
    private function trace(string $start = '2026-12-07 03:00:00', int $n = 5): array
    {
        $t = CarbonImmutable::parse($start, 'UTC');

        return array_map(fn (int $i): array => [$t->addSeconds($i * 60)->toDateTimeString(), 6.7100 + $i * 0.0005, 79.9070], range(0, $n - 1));
    }

    private function osrmOk(float $confidence = 0.92, int $tracepoints = 5): array
    {
        return [
            'code' => 'Ok',
            'matchings' => [['confidence' => $confidence, 'geometry' => ['coordinates' => [[79.9070, 6.7100], [79.9071, 6.7120], [79.9070, 6.7140]]]]],
            'tracepoints' => array_fill(0, $tracepoints, ['location' => [79.907, 6.71]]),
        ];
    }

    public function test_confident_match_is_stored_as_lat_lng_geometry_and_raw_points_stay_untouched(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->osrmOk())]);
        $rep = $this->representative();
        $this->points($rep, $this->trace());

        $result = $this->matchRoutes();

        $this->assertSame(1, $result['matched']);
        $row = DB::table('gps_route_matches')->first();
        $this->assertSame('matched', $row->status);
        $this->assertSame([[[6.71, 79.907], [6.712, 79.9071], [6.714, 79.907]]], json_decode($row->geometry, true));
        $this->assertSame(5, DB::table('gps_locations')->count());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/match/v1/driving/79.907,6.71;') && str_contains($r->url(), 'timestamps='));
    }

    public function test_low_confidence_and_low_coverage_fall_back_to_raw_gps(): void
    {
        Http::fakeSequence('osrm.test/*')->push($this->osrmOk(0.2))->push($this->osrmOk(0.9, 2))->whenEmpty(Http::response(['code' => 'NoRoute'], 400));
        $rep = $this->representative();
        $this->points($rep, $this->trace());
        $this->points($rep, $this->trace('2026-12-07 06:00:00'));

        $result = $this->matchRoutes();

        $this->assertSame(0, $result['matched']);
        $this->assertSame(2, $result['unmatched']);
        $this->assertEqualsCanonicalizing(['low_confidence', 'low_coverage'], DB::table('gps_route_matches')->pluck('reason')->all());
        $this->assertNull(DB::table('gps_route_matches')->whereNotNull('geometry')->first());
    }

    public function test_no_match_answer_is_stored_as_unmatched(): void
    {
        Http::fake(['osrm.test/*' => Http::response(['code' => 'NoMatch'], 400)]);
        $this->points($this->representative(), $this->trace());

        $this->assertSame(1, $this->matchRoutes()['unmatched']);
        $this->assertSame('no_match', DB::table('gps_route_matches')->value('reason'));
    }

    public function test_provider_failure_writes_nothing_and_is_retried_next_run(): void
    {
        Http::fakeSequence('osrm.test/*')->push('boom', 500)->push($this->osrmOk());
        $this->points($this->representative(), $this->trace());

        $first = $this->matchRoutes();
        $this->assertTrue($first['provider_unavailable']);
        $this->assertSame(0, DB::table('gps_route_matches')->count());
        $this->assertSame(5, DB::table('gps_locations')->count());

        $this->assertSame(1, $this->matchRoutes()['matched']);
    }

    public function test_connection_failure_is_reported_as_unavailable(): void
    {
        Http::fake(['osrm.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('down')]);
        $this->expectException(MapMatchingUnavailable::class);
        (new OsrmMapMatcher('http://osrm.test'))->match([['lat' => 6.7, 'lng' => 79.9, 'accuracy' => 5.0, 'timestamp' => 1], ['lat' => 6.71, 'lng' => 79.9, 'accuracy' => 5.0, 'timestamp' => 61]]);
    }

    public function test_long_time_gaps_split_stretches_and_chunks_respect_the_point_limit(): void
    {
        config(['erp.gps.matching.max_points_per_request' => 3]);
        Http::fake(['osrm.test/*' => Http::response($this->osrmOk(0.9, 3))]);
        $rep = $this->representative();
        $this->points($rep, $this->trace('2026-12-07 03:00:00', 5)); // 3 + 2
        $this->points($rep, $this->trace('2026-12-07 05:00:00', 3)); // after a 2 h gap

        $this->matchRoutes();

        $this->assertSame(3, DB::table('gps_route_matches')->count());
        $this->assertSame([3, 2, 3], DB::table('gps_route_matches')->orderBy('started_at')->pluck('point_count')->map(fn ($c) => (int) $c)->all());
    }

    public function test_recent_open_stretch_waits_until_it_settles(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->osrmOk())]);
        $now = CarbonImmutable::now('UTC');
        $this->points($this->representative(), array_map(fn (int $i): array => [$now->subMinutes(5 - $i)->toDateTimeString(), 6.71 + $i * 0.0005, 79.907], range(0, 4)));

        $this->assertSame(0, $this->matchRoutes($now->subDay())['matched']);
        Http::assertNothingSent();
    }

    public function test_matched_stretch_is_cached_and_late_points_trigger_a_rematch_of_that_stretch_only(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->osrmOk())]);
        $rep = $this->representative();
        $this->points($rep, $this->trace());
        $this->matchRoutes();
        $this->matchRoutes();
        Http::assertSentCount(1); // second run reuses the cache

        $this->points($rep, [['2026-12-07 03:02:30', 6.7111, 79.9070]]); // uploaded late, inside the stretch
        $result = $this->matchRoutes();

        $this->assertSame(1, $result['stale_removed']);
        $this->assertSame(1, $result['matched']);
        $this->assertSame(6, (int) DB::table('gps_route_matches')->value('point_count'));
    }

    public function test_history_exposes_matched_route_and_my_route_is_limited_to_the_caller(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->osrmOk())]);
        $viewer = $this->actingWithPermissions(['gps.view']);
        $rep = $this->representative();
        $this->points($rep, $this->trace());
        $this->matchRoutes();

        $res = $this->getJson("/api/v1/gps/history?sales_representative_id={$rep->ulid}&date=2026-12-07")->assertOk();
        $this->assertSame(1, $res->json('data.matched_route.matched_segments'));
        $this->assertSame(0, $res->json('data.matched_route.points_not_yet_processed'));
        $this->assertSame([6.71, 79.907], $res->json('data.matched_route.segments.0.parts.0.0'));
        $this->assertSame('osrm', $res->json('data.matched_route.provider'));

        $other = $this->representativeUser(['mobile.sync']);
        \Laravel\Sanctum\Sanctum::actingAs($other);
        $mine = $this->getJson('/api/v1/gps/my-route?date=2026-12-07')->assertOk();
        $this->assertSame([], $mine->json('data.matched_route.segments'));

        \Laravel\Sanctum\Sanctum::actingAs($this->userWithPermissions(['gps.view']));
        $this->getJson('/api/v1/gps/my-route?date=2026-12-07')->assertForbidden();
        $this->assertNotNull($viewer);
    }

    public function test_ingestion_ignores_points_stamped_in_the_future_and_duplicates(): void
    {
        $rep = $this->representative();
        $service = app(\App\Modules\GPS\Services\GpsIngestionService::class);
        $now = CarbonImmutable::now('UTC');
        $point = fn (string $id, CarbonImmutable $at): array => ['client_point_id' => $id, 'latitude' => 6.7, 'longitude' => 79.9, 'recorded_at' => $at->toIso8601String()];
        $batch = [
            $point('01JTESTPOINT00000000000001', $now->subMinutes(1)),
            $point('01JTESTPOINT00000000000002', $now->addHours(3)), // clock far ahead
        ];

        $this->assertSame(1, $service->ingest($this->deviceId, $rep->id, null, $batch));
        $this->assertSame(0, $service->ingest($this->deviceId, $rep->id, null, $batch)); // resend: nothing new
        $this->assertSame(1, DB::table('gps_locations')->count());
    }

    public function test_gap_between_points_gets_an_estimated_road_route_exposed_as_a_link(): void
    {
        Http::fake(['osrm.test/route/*' => Http::response(['code' => 'Ok', 'routes' => [['distance' => 4000.0, 'geometry' => ['coordinates' => [[79.907, 6.71], [79.915, 6.72], [79.92, 6.73]]]]]])]);
        $this->actingWithPermissions(['gps.view']);
        $rep = $this->representative();
        $this->points($rep, [
            ['2026-12-07 03:00:00', 6.71, 79.907],
            ['2026-12-07 04:00:00', 6.73, 79.92],
            ['2026-12-08 04:00:00', 6.71, 79.907], // next day: never joined to the day before
        ]);

        $this->assertSame(1, $this->matchRoutes()['links']);
        $this->assertSame(0, $this->matchRoutes()['links']);
        Http::assertSentCount(1); // cached on the second run

        $res = $this->getJson("/api/v1/gps/history?sales_representative_id={$rep->ulid}&date=2026-12-07")->assertOk();
        $this->assertTrue($res->json('data.matched_route.configured'));
        $this->assertCount(1, $res->json('data.matched_route.links'));
        $this->assertSame([6.72, 79.915], $res->json('data.matched_route.links.0.line.1'));

        $this->points($rep, [['2026-12-07 03:30:00', 6.72, 79.915]]); // late upload inside the gap
        $this->assertSame(2, $this->matchRoutes()['links']);
        $this->assertSame(2, DB::table('gps_route_links')->count());
    }

    public function test_implausible_gap_routes_are_stored_without_geometry(): void
    {
        Http::fake(['osrm.test/route/*' => Http::response(['code' => 'Ok', 'routes' => [['distance' => 90000.0, 'geometry' => ['coordinates' => [[79.907, 6.71], [79.92, 6.73]]]]]])]);
        $this->points($this->representative(), [['2026-12-07 03:00:00', 6.71, 79.907], ['2026-12-07 04:00:00', 6.73, 79.92]]);

        $this->assertSame(0, $this->matchRoutes()['links']);
        $this->assertSame('detour', DB::table('gps_route_links')->value('reason'));
        $this->assertNull(DB::table('gps_route_links')->value('geometry'));
    }

    public function test_moving_look_back_window_does_not_rebuild_a_stretch_it_cuts_through(): void
    {
        Http::fake(['osrm.test/*' => Http::response($this->osrmOk())]);
        $this->points($this->representative(), $this->trace());
        $this->matchRoutes();

        $result = $this->matchRoutes(CarbonImmutable::parse('2026-12-07 03:02:00', 'UTC'));

        $this->assertSame(0, $result['stale_removed']);
        $this->assertSame(5, (int) DB::table('gps_route_matches')->value('point_count'));
        Http::assertSentCount(1);
    }

    public function test_no_provider_configured_leaves_everything_raw(): void
    {
        config(['erp.gps.matching.provider' => 'none']);
        $this->app->forgetInstance(MapMatcher::class);
        $this->assertSame('none', app(MapMatcher::class)->name());
        $this->assertSame(0, MatchedPath::none()->matchedPoints);
    }
}
