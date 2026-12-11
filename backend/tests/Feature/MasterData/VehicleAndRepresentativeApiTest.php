<?php

namespace Tests\Feature\MasterData;

use App\Modules\Core\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Services\DeviceService;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class VehicleAndRepresentativeApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_vehicle_crud_search_and_duplicate_registration(): void
    {
        $this->actingWithPermissions(['master_data.vehicles.view', 'master_data.vehicles.manage']);

        $id = $this->postJson('/api/v1/master-data/vehicles', [
            'code' => 'VAN-01', 'registration_number' => 'UVA-1234', 'branch_id' => $this->branch->ulid,
            'vehicle_type' => 'lorry', 'load_capacity_kg' => '1500.50', 'insurance_expiry' => '2027-06-30',
        ])->assertCreated()
            ->assertJsonPath('data.load_capacity_kg', '1500.50')
            ->assertJsonPath('data.insurance_expiry', '2027-06-30')
            ->assertJsonPath('data.current_assignment', null)
            ->json('data.id');

        $this->postJson('/api/v1/master-data/vehicles', [
            'code' => 'VAN-02', 'registration_number' => 'UVA-1234', 'branch_id' => $this->branch->ulid, 'vehicle_type' => 'Lorry Truck',
        ])->assertStatus(422)->assertJsonValidationErrors(['registration_number', 'vehicle_type'], 'error.details');

        $this->patchJson("/api/v1/master-data/vehicles/{$id}", ['current_odometer_km' => 12000])->assertOk()->assertJsonPath('data.current_odometer_km', 12000);
        $this->getJson('/api/v1/master-data/vehicles?search=uva-12')->assertOk()->assertJsonCount(1, 'data');
        $this->assertAudited('vehicle_created');
    }

    public function test_assigning_a_vehicle_closes_the_previous_assignment_and_is_audited(): void
    {
        $this->actingWithPermissions(['master_data.vehicles.view', 'master_data.vehicles.manage']);
        $vehicle = $this->vehicle();
        $first = $this->representative();
        $second = $this->representative();
        $routeUlid = DB::table('sales_routes')->where('id', $this->salesRouteId())->value('ulid');

        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/assign", [
            'sales_representative_id' => $first->ulid, 'sales_route_id' => $routeUlid, 'driver_name' => 'Nimal', 'assigned_from' => '2026-12-01 06:00:00',
        ])->assertCreated()->assertJsonPath('data.sales_representative.id', $first->ulid)->assertJsonPath('data.assigned_to', null);

        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/assign", [
            'sales_representative_id' => $second->ulid, 'assigned_from' => '2026-11-30 06:00:00',
        ])->assertStatus(422)->assertJsonPath('error.code', 'ASSIGNMENT_OVERLAP');

        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/assign", [
            'sales_representative_id' => $second->ulid, 'assigned_from' => '2026-12-05 06:00:00',
        ])->assertCreated();

        $this->assertSame(1, DB::table('vehicle_assignments')->where('vehicle_id', $vehicle->id)->whereNull('assigned_to')->count());
        $this->getJson("/api/v1/master-data/vehicles/{$vehicle->ulid}")->assertOk()->assertJsonPath('data.current_assignment.sales_representative.id', $second->ulid);
        $this->getJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/assignments")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.assigned_to', '2026-12-05T06:00:00Z');
        $this->getJson('/api/v1/master-data/vehicles?is_assigned=1')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/deactivate")->assertStatus(409)->assertJsonPath('error.code', 'VEHICLE_ASSIGNED');
        $this->postJson("/api/v1/master-data/sales-representatives/{$second->ulid}/deactivate")->assertForbidden();

        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/unassign")->assertOk();
        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/unassign")->assertStatus(409)->assertJsonPath('error.code', 'VEHICLE_NOT_ASSIGNED');
        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');

        $audit = $this->assertAudited('vehicle_assigned', $vehicle->id);
        $this->assertSame($first->id, json_decode($audit->old_values, true)['sales_representative_id']);
        $this->assertAudited('vehicle_unassigned', $vehicle->id);
    }

    public function test_inactive_representatives_cannot_be_assigned(): void
    {
        $this->actingWithPermissions(['master_data.vehicles.manage']);
        $vehicle = $this->vehicle();
        $inactive = $this->representative(['status' => 'inactive']);

        $this->postJson("/api/v1/master-data/vehicles/{$vehicle->ulid}/assign", ['sales_representative_id' => $inactive->ulid])
            ->assertStatus(422)->assertJsonValidationErrors(['sales_representative_id'], 'error.details');
    }

    public function test_representative_is_created_linked_to_a_user_and_moved_between_branches(): void
    {
        $this->actingWithPermissions(['master_data.representatives.view', 'master_data.representatives.manage']);
        $user = User::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);

        $id = $this->postJson('/api/v1/master-data/sales-representatives', [
            'code' => 'REP-01', 'name' => 'Kasun Perera', 'branch_id' => $this->branch->ulid, 'user_id' => $user->ulid,
            'nic_number' => '199012345678', 'joined_on' => '2026-01-15',
        ])->assertCreated()
            ->assertJsonPath('data.user.id', $user->ulid)
            ->assertJsonPath('data.cash_holding_limit', '0.00')
            ->assertJsonMissingPath('data.user_id')
            ->json('data.id');
        $representative = SalesRepresentative::query()->where('ulid', $id)->firstOrFail();
        $created = $this->assertAudited('representative_created', $representative->id);
        $this->assertSame('********5678', json_decode($created->new_values, true)['nic_number']);

        $this->postJson('/api/v1/master-data/sales-representatives', [
            'code' => 'REP-02', 'name' => 'Other', 'branch_id' => $this->branch->ulid, 'user_id' => $user->ulid,
        ])->assertStatus(422)->assertJsonValidationErrors(['user_id'], 'error.details');

        $this->patchJson("/api/v1/master-data/sales-representatives/{$id}", ['branch_id' => $otherBranch->ulid])
            ->assertOk()->assertJsonPath('data.branch.id', $otherBranch->ulid);
        $audit = $this->assertAudited('representative_assignment_changed', $representative->id);
        $this->assertSame($otherBranch->id, json_decode($audit->new_values, true)['branch_id']);

        $this->getJson("/api/v1/master-data/sales-representatives?branch_id={$otherBranch->ulid}&has_user=1")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_device_ownership_follows_the_linked_user_and_cannot_be_opened_up(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage']);
        $owner = User::factory()->create();
        $newOwner = User::factory()->create();
        $representative = $this->representative(['user_id' => $owner->id]);
        $device = MobileDevice::query()->create(['ulid' => (string) Str::ulid(), 'device_identifier' => 'dev-1', 'platform' => 'android', 'status' => 'active']);
        DB::table('device_assignments')->insert([
            'mobile_device_id' => $device->id, 'sales_representative_id' => $representative->id, 'assigned_from' => now()->subDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $devices = app(DeviceService::class);

        $this->patchJson("/api/v1/master-data/sales-representatives/{$representative->ulid}", ['user_id' => null])
            ->assertStatus(409)->assertJsonPath('error.code', 'REPRESENTATIVE_HAS_DEVICE');

        $this->patchJson("/api/v1/master-data/sales-representatives/{$representative->ulid}", ['user_id' => $newOwner->ulid])->assertOk();
        $this->assertSame($device->id, $devices->resolveActiveDevice('dev-1', $newOwner)->id);

        $this->expectExceptionMessage('This device is assigned to another sales representative.');
        $devices->resolveActiveDevice('dev-1', $owner);
    }
}
