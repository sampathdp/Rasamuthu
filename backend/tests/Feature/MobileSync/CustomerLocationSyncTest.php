<?php

namespace Tests\Feature\MobileSync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class CustomerLocationSyncTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const DEVICE = 'android-location-device-01';

    public function test_a_representative_saves_the_location_of_their_own_customer_only(): void
    {
        $this->setUpErp();
        $rep = $this->userWithPermissions(['mobile.sync', 'master_data.customers.update']);
        $representativeId = DB::table('sales_representatives')->insertGetId([
            'ulid' => (string) Str::ulid(), 'branch_id' => $this->branch->id, 'user_id' => $rep->id,
            'code' => 'REP01', 'name' => 'Route rep', 'cash_holding_limit' => '0', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/mobile/devices', ['device_identifier' => self::DEVICE, 'platform' => 'android'])->assertCreated();
        Sanctum::actingAs($this->userWithPermissions(['mobile.devices.manage']));
        $deviceUlid = DB::table('mobile_devices')->where('device_identifier', self::DEVICE)->value('ulid');
        $this->postJson("/api/v1/mobile/devices/{$deviceUlid}/approve", ['sales_representative_id' => $representativeId])->assertOk();
        Sanctum::actingAs($rep);

        $own = $this->customer(['default_sales_representative_id' => $representativeId]);
        $other = $this->customer();

        $items = array_map(fn (string $customerId): array => [
            'client_transaction_id' => (string) Str::ulid(),
            'type' => 'customer_location',
            'payload' => ['customer_id' => $customerId, 'latitude' => '6.9270790', 'longitude' => '79.8612440'],
        ], [$own->ulid, $other->ulid]);

        $this->postJson('/api/v1/mobile/sync', ['batch_id' => (string) Str::ulid(), 'items' => $items], ['X-Device-Id' => self::DEVICE])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'processed')
            ->assertJsonPath('data.results.1.status', 'rejected')
            ->assertJsonPath('data.results.1.error_code', 'NOT_FOUND');

        $this->assertSame('6.9270790', $own->refresh()->latitude);
        $this->assertSame('79.8612440', $own->longitude);
        $this->assertNull($other->refresh()->latitude);
    }
}
