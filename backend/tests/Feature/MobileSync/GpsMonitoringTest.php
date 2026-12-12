<?php

namespace Tests\Feature\MobileSync;

use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class GpsMonitoringTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private int $deviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->deviceId = (int) DB::table('mobile_devices')->insertGetId([
            'ulid' => (string) Str::ulid(), 'device_identifier' => 'dev-'.Str::random(8), 'platform' => 'android',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<array{0: string, 1: float, 2: float}>  $points  [recorded_at UTC, lat, lng]
     */
    private function points(SalesRepresentative $representative, array $points): void
    {
        foreach ($points as [$at, $lat, $lng]) {
            DB::table('gps_locations')->insert([
                'mobile_device_id' => $this->deviceId, 'sales_representative_id' => $representative->id,
                'client_point_id' => (string) Str::ulid(), 'latitude' => $lat, 'longitude' => $lng,
                'accuracy_meters' => 12.5, 'event_type' => 'track', 'recorded_at' => $at, 'received_at' => $at,
            ]);
        }
    }

    public function test_history_returns_ordered_points_gaps_distance_and_the_planned_route(): void
    {
        $this->actingWithPermissions(['gps.view']);
        $representative = $this->representative();
        // 2026-12-07 is a Monday; Asia/Colombo is UTC+05:30.
        $this->points($representative, [
            ['2026-12-07 03:01:00', 6.7106, 79.9074],
            ['2026-12-07 03:00:00', 6.7100, 79.9070],
            ['2026-12-07 03:20:00', 6.7200, 79.9100],
            ['2026-12-06 10:00:00', 6.9, 79.9], // previous business day
        ]);
        $route = SalesRoute::query()->create(['branch_id' => $this->branch->id, 'code' => 'PND', 'name' => 'Panadura Town', 'is_active' => true]);
        DB::table('sales_route_schedules')->insert([
            'ulid' => (string) Str::ulid(), 'sales_route_id' => $route->id, 'day_of_week' => 1, 'sales_representative_id' => $representative->id,
            'effective_from' => '2026-12-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customer = $this->customer();
        DB::table('customer_route_assignments')->insert([
            'customer_id' => $customer->id, 'sales_route_id' => $route->id, 'visit_sequence' => 1,
            'assigned_from' => '2026-12-01 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->getJson("/api/v1/gps/history?sales_representative_id={$representative->ulid}&date=2026-12-07&gap_minutes=5")->assertOk();

        $this->assertSame(3, $response->json('data.summary.point_count'));
        $this->assertSame('2026-12-07T03:00:00Z', $response->json('data.points.0.recorded_at'));
        $this->assertCount(1, $response->json('data.summary.gaps'));
        $this->assertSame(19, $response->json('data.summary.gaps.0.minutes'));
        $this->assertGreaterThan(1, $response->json('data.summary.distance_km'));
        $this->assertSame('PND', $response->json('data.planned.0.sales_route.code'));
        $this->assertSame($customer->ulid, $response->json('data.planned.0.customers.0.id'));
        $this->assertArrayNotHasKey('latitude', $response->json('data.planned.0.customers.0'));
    }

    public function test_history_can_be_selected_by_route_through_the_schedule(): void
    {
        $this->actingWithPermissions(['gps.view']);
        $representative = $this->representative();
        $route = SalesRoute::query()->create(['branch_id' => $this->branch->id, 'code' => 'MRT', 'name' => 'Moratuwa', 'is_active' => true]);
        DB::table('sales_route_schedules')->insert([
            'ulid' => (string) Str::ulid(), 'sales_route_id' => $route->id, 'day_of_week' => 2, 'sales_representative_id' => $representative->id,
            'effective_from' => '2026-12-01', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson("/api/v1/gps/history?sales_route_id={$route->ulid}&date=2026-12-08")
            ->assertOk()->assertJsonPath('data.sales_representative.id', $representative->ulid)->assertJsonPath('data.summary.point_count', 0);

        $this->getJson("/api/v1/gps/history?sales_route_id={$route->ulid}&date=2026-12-09")->assertNotFound()->assertJsonPath('error.code', 'NO_SCHEDULE');
    }

    public function test_latest_reports_status_per_representative(): void
    {
        $this->actingWithPermissions(['gps.view']);
        $reporting = $this->representative();
        $stale = $this->representative();
        $silent = $this->representative();
        $now = CarbonImmutable::now('UTC');
        $this->points($reporting, [[$now->subMinutes(30)->toDateTimeString(), 6.7, 79.9], [$now->subMinutes(2)->toDateTimeString(), 6.71, 79.91]]);
        $this->points($stale, [[$now->subHours(3)->toDateTimeString(), 6.8, 79.95]]);

        $rows = collect($this->getJson('/api/v1/gps/latest?stale_minutes=15')->assertOk()->json('data'))->keyBy('sales_representative.id');

        $this->assertSame('reporting', $rows[$reporting->ulid]['tracking_status']);
        $this->assertSame('6.7100000', $rows[$reporting->ulid]['latest_point']['latitude']);
        $this->assertSame('stale', $rows[$stale->ulid]['tracking_status']);
        $this->assertSame('no_data', $rows[$silent->ulid]['tracking_status']);
        $this->assertNull($rows[$silent->ulid]['latest_point']);
    }

    public function test_gps_endpoints_require_gps_view(): void
    {
        $representative = $this->representative();
        $this->actingWithPermissions(['mobile.sync', 'sales.invoices.view']);

        $this->getJson('/api/v1/gps/latest')->assertForbidden();
        $this->getJson("/api/v1/gps/history?sales_representative_id={$representative->ulid}&date=2026-12-07")->assertForbidden();
    }
}
