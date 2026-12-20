<?php

namespace Tests\Feature\MobileSync;

use App\Modules\GPS\Services\TrackingSchedule;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class GpsTrackingScheduleTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_days_off_can_be_added_listed_and_removed(): void
    {
        $this->actingWithPermissions(['master_data.representatives.view', 'master_data.representatives.manage']);
        $url = "/api/v1/master-data/sales-representatives/{$this->representative()->ulid}/days-off";
        $date = now('Asia/Colombo')->addDay()->toDateString();

        $this->postJson($url, ['date' => $date])->assertCreated()->assertJsonPath('data.days_off.0.date', $date);
        $this->postJson($url, ['date' => $date])->assertCreated()->assertJsonCount(1, 'data.days_off');
        $this->postJson($url, ['date' => '2020-01-01'])->assertUnprocessable();
        $this->deleteJson("{$url}/{$date}")->assertOk()->assertJsonCount(0, 'data.days_off');
    }

    public function test_changing_days_off_needs_the_manage_permission(): void
    {
        $this->actingWithPermissions(['master_data.representatives.view']);
        $url = "/api/v1/master-data/sales-representatives/{$this->representative()->ulid}/days-off";

        $this->postJson($url, ['date' => now('Asia/Colombo')->toDateString()])->assertForbidden();
    }

    public function test_only_points_in_working_hours_on_working_days_are_allowed(): void
    {
        config(['erp.gps.tracking_start' => '07:30', 'erp.gps.tracking_end' => '20:30']);
        $representative = $this->representative();
        DB::table('sales_representative_days_off')->insert(['sales_representative_id' => $representative->id, 'off_date' => '2026-12-22']);

        // Asia/Colombo is UTC+05:30, so 07:30 local is 02:00 UTC and 20:30 local is 15:00 UTC.
        $allowed = app(TrackingSchedule::class)->allowed([
            ['recorded_at' => '2026-12-21T01:59:00Z'],
            ['recorded_at' => '2026-12-21T02:00:00Z'],
            ['recorded_at' => '2026-12-21T14:59:00Z'],
            ['recorded_at' => '2026-12-21T15:00:00Z'],
            ['recorded_at' => '2026-12-22T05:00:00Z'],
        ], $representative->id);

        $this->assertSame(['2026-12-21T02:00:00Z', '2026-12-21T14:59:00Z'], array_column($allowed, 'recorded_at'));
    }
}
