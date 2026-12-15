<?php

namespace Tests\Feature\MasterData;

use App\Modules\Core\Models\Branch;
use App\Modules\Representatives\Services\SalesRepresentativeService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class WarehouseApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const MANAGE = ['master_data.warehouses.view', 'master_data.warehouses.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_warehouse_is_created_with_a_default_location(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $id = $this->postJson('/api/v1/master-data/warehouses', [
            'code' => 'FG-MAIN', 'name' => 'Finished goods store', 'branch_id' => $this->branch->ulid, 'warehouse_type' => 'finished_goods',
        ])->assertCreated()
            ->assertJsonPath('data.branch.code', 'HO')
            ->assertJsonPath('data.allow_negative_stock', false)
            ->assertJsonPath('data.locations.0.code', 'MAIN')
            ->json('data.id');

        $this->assertAudited('warehouse_created', (int) Warehouse::query()->where('ulid', $id)->value('id'));
        $this->getJson('/api/v1/master-data/warehouses?warehouse_type=finished_goods&branch_id='.$this->branch->ulid)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_representative_warehouses_are_managed_with_the_representative(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $representative = $this->representative();

        $this->postJson('/api/v1/master-data/warehouses', ['code' => 'REP-0', 'name' => 'Rep stock', 'branch_id' => $this->branch->ulid, 'warehouse_type' => 'representative'])
            ->assertStatus(422)->assertJsonPath('error.code', 'WAREHOUSE_REPRESENTATIVE_REQUIRED');

        $warehouse = app(SalesRepresentativeService::class)->ensureWarehouse($representative);
        $this->assertSame($warehouse->id, app(SalesRepresentativeService::class)->ensureWarehouse($representative)->id);
        $this->getJson("/api/v1/master-data/warehouses/{$warehouse->ulid}")
            ->assertOk()->assertJsonPath('data.warehouse_type', 'representative')->assertJsonPath('data.sales_representative.id', $representative->ulid);
        $this->patchJson("/api/v1/master-data/warehouses/{$warehouse->ulid}", ['warehouse_type' => 'general'])
            ->assertStatus(422)->assertJsonPath('error.code', 'WAREHOUSE_REPRESENTATIVE_NOT_ALLOWED');
    }

    public function test_history_locks_branch_type_and_account_but_not_name_or_negative_stock_policy(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'accounting.accounts.manage']);
        $warehouse = $this->warehouse();
        $this->receiveStock($this->product(), $warehouse, '5', '10.00');
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);

        $this->patchJson("/api/v1/master-data/warehouses/{$warehouse->ulid}", ['branch_id' => $otherBranch->ulid])
            ->assertStatus(409)->assertJsonPath('error.code', 'WAREHOUSE_HAS_STOCK_HISTORY');
        $this->patchJson("/api/v1/master-data/warehouses/{$warehouse->ulid}", ['warehouse_type' => 'damaged'])->assertStatus(409);
        $this->patchJson("/api/v1/master-data/warehouses/{$warehouse->ulid}", ['inventory_account_id' => DB::table('accounts')->where('code', '1310')->value('ulid')])
            ->assertStatus(409);

        $this->patchJson("/api/v1/master-data/warehouses/{$warehouse->ulid}", ['name' => 'Renamed', 'allow_negative_stock' => true])
            ->assertOk()->assertJsonPath('data.allow_negative_stock', true);
        $this->assertAudited('warehouse_negative_stock_policy_changed', $warehouse->id);
    }

    public function test_inventory_account_requires_accounting_permission(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/master-data/warehouses', [
            'code' => 'RM', 'name' => 'Raw', 'branch_id' => $this->branch->ulid, 'warehouse_type' => 'raw_material',
            'inventory_account_id' => DB::table('accounts')->where('code', '1310')->value('ulid'),
        ])->assertForbidden();
    }

    public function test_a_warehouse_holding_stock_cannot_be_deactivated(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $stocked = $this->warehouse();
        $this->receiveStock($this->product(), $stocked, '5', '10.00');
        $empty = $this->warehouse();

        $this->postJson("/api/v1/master-data/warehouses/{$stocked->ulid}/deactivate")
            ->assertStatus(409)->assertJsonPath('error.code', 'WAREHOUSE_HAS_STOCK');
        $this->postJson("/api/v1/master-data/warehouses/{$empty->ulid}/deactivate")
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertAudited('warehouse_deactivated', $empty->id);
    }

    public function test_view_permission_cannot_manage(): void
    {
        $warehouse = $this->warehouse();
        $this->actingWithPermissions(['master_data.warehouses.view']);

        $this->getJson("/api/v1/master-data/warehouses/{$warehouse->ulid}")->assertOk()->assertJsonMissingPath('data.branch_id');
        $this->patchJson("/api/v1/master-data/warehouses/{$warehouse->ulid}", ['name' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/master-data/warehouses/{$warehouse->ulid}/deactivate")->assertForbidden();
    }
}
