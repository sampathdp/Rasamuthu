<?php

namespace Tests\Feature\MasterData;

use App\Modules\Core\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Services\DeviceService;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Services\SalesRepresentativeService;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class RepresentativeApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_a_representative_gets_their_own_stock_warehouse_that_follows_them_between_branches(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage']);
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);

        $id = $this->postJson('/api/v1/master-data/sales-representatives', ['code' => 'REP-WH', 'name' => 'Stock owner', 'branch_id' => $this->branch->ulid])
            ->assertCreated()->json('data.id');
        $representative = SalesRepresentative::query()->where('ulid', $id)->firstOrFail();

        $warehouse = Warehouse::query()->where('sales_representative_id', $representative->id)->firstOrFail();
        $this->assertSame(WarehouseType::Representative, $warehouse->warehouse_type);
        $this->assertSame($this->branch->id, (int) $warehouse->branch_id);

        $this->patchJson("/api/v1/master-data/sales-representatives/{$id}", ['branch_id' => $otherBranch->ulid])->assertOk();
        $this->assertSame($otherBranch->id, (int) $warehouse->refresh()->branch_id);

        $this->receiveStock($this->product(), $warehouse, '5', '10.00');
        $this->patchJson("/api/v1/master-data/sales-representatives/{$id}", ['branch_id' => $this->branch->ulid])
            ->assertStatus(409)->assertJsonPath('error.code', 'REPRESENTATIVE_HAS_STOCK_HISTORY');
        $this->postJson("/api/v1/master-data/sales-representatives/{$id}/deactivate")
            ->assertStatus(409)->assertJsonPath('error.code', 'REPRESENTATIVE_HAS_STOCK');
    }

    public function test_a_representative_gets_their_own_cash_float_when_created(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage']);

        $id = $this->postJson('/api/v1/master-data/sales-representatives', ['code' => 'REP-FL', 'name' => 'Float owner', 'branch_id' => $this->branch->ulid])
            ->assertCreated()->json('data.id');
        $representative = SalesRepresentative::query()->where('ulid', $id)->firstOrFail();

        $float = CashBankAccount::query()->where('sales_representative_id', $representative->id)->get();
        $this->assertCount(1, $float);
        $this->assertSame('cash', $float->first()->account_kind);
        $this->assertTrue($float->first()->is_active);
        $this->assertSame($this->branch->id, (int) $float->first()->branch_id);
        $this->assertStringStartsWith('FLT-', $float->first()->code);
    }

    public function test_ensure_float_is_idempotent_and_backfills_a_representative_without_one(): void
    {
        $representative = SalesRepresentative::factory()->create(['branch_id' => $this->branch->id]);
        $service = app(SalesRepresentativeService::class);

        $this->assertSame(0, CashBankAccount::query()->where('sales_representative_id', $representative->id)->count());

        $first = $service->ensureFloat($representative);
        $second = $service->ensureFloat($representative);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, CashBankAccount::query()->where('sales_representative_id', $representative->id)->count());

        $this->artisan('representatives:ensure-floats')->assertSuccessful();
        $this->assertSame(1, CashBankAccount::query()->where('sales_representative_id', $representative->id)->count());
    }

    public function test_reactivating_a_representative_restores_a_missing_float(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage']);
        $id = $this->postJson('/api/v1/master-data/sales-representatives', ['code' => 'REP-RA', 'name' => 'Comes back', 'branch_id' => $this->branch->ulid])
            ->assertCreated()->json('data.id');
        $representative = SalesRepresentative::query()->where('ulid', $id)->firstOrFail();
        $this->postJson("/api/v1/master-data/sales-representatives/{$id}/deactivate")->assertOk();
        CashBankAccount::query()->where('sales_representative_id', $representative->id)->update(['is_active' => false]);

        $this->postJson("/api/v1/master-data/sales-representatives/{$id}/activate")->assertOk();

        $this->assertSame(1, CashBankAccount::query()->where('sales_representative_id', $representative->id)->where('is_active', true)->count());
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

    public function test_representative_login_is_created_with_the_representative(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage', 'users.manage']);
        $payload = [
            'name' => 'Nimal Silva', 'branch_id' => $this->branch->ulid, 'phone' => '0771234567',
            'login' => ['username' => 'nimal_silva', 'password' => 'Str0ngPassword1'],
        ];

        $id = $this->postJson('/api/v1/master-data/sales-representatives', $payload)
            ->assertCreated()->assertJsonPath('data.user.username', 'nimal_silva')->json('data.id');

        $user = User::query()->where('username', 'nimal_silva')->firstOrFail();
        $this->assertSame($user->id, SalesRepresentative::query()->where('ulid', $id)->firstOrFail()->user_id);
        $this->assertTrue($user->roles()->where('code', 'sales_representative')->exists());
        $this->assertTrue($user->must_change_password);

        $this->postJson('/api/v1/master-data/sales-representatives', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['login.username'], 'error.details');
        $this->postJson('/api/v1/master-data/sales-representatives', ['name' => 'Both', 'branch_id' => $this->branch->ulid, 'user_id' => $user->ulid, 'login' => ['username' => 'x_y', 'password' => 'Str0ngPassword1']])
            ->assertStatus(422);
    }

    public function test_representative_login_needs_the_users_manage_permission(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage']);

        $this->postJson('/api/v1/master-data/sales-representatives', [
            'name' => 'No Rights', 'branch_id' => $this->branch->ulid, 'login' => ['username' => 'no_rights', 'password' => 'Str0ngPassword1'],
        ])->assertStatus(422)->assertJsonValidationErrors(['login'], 'error.details');
        $this->assertDatabaseMissing('users', ['username' => 'no_rights']);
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
