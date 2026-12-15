<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Services\SalesRepresentativeService;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * A representative sees and sells only the stock of their own warehouse; the main
 * warehouse and other representatives' stock never reach them.
 */
class RepresentativeStockIsolationTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const REP_PERMISSIONS = ['master_data.products.view', 'master_data.warehouses.view', 'inventory.view', 'sales.invoices.view', 'sales.invoices.create', 'master_data.customers.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * @return array{user: User, warehouse: Warehouse}
     */
    private function repWithWarehouse(): array
    {
        $user = $this->representativeUser(self::REP_PERMISSIONS);
        $representative = SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail();

        return ['user' => $user, 'warehouse' => app(SalesRepresentativeService::class)->ensureWarehouse($representative)];
    }

    public function test_creating_a_representative_creates_their_stock_account_once(): void
    {
        $this->actingWithPermissions(['master_data.representatives.manage']);

        $response = $this->postJson('/api/v1/master-data/sales-representatives', ['branch_id' => $this->branch->ulid, 'name' => 'Stock Rep'])->assertCreated();

        $representative = SalesRepresentative::query()->where('ulid', $response->json('data.id'))->firstOrFail();
        $warehouse = Warehouse::query()->where('sales_representative_id', $representative->id)->firstOrFail();
        $this->assertSame(WarehouseType::Representative, $warehouse->warehouse_type);
        $this->assertTrue($warehouse->is_sellable_stock);
        $this->assertSame(1, $warehouse->locations()->count());
        $this->assertSame($warehouse->id, app(SalesRepresentativeService::class)->ensureWarehouse($representative)->id);
        $this->assertSame(1, Warehouse::query()->where('sales_representative_id', $representative->id)->count());
    }

    public function test_a_representative_sees_only_their_own_stock(): void
    {
        ['user' => $user, 'warehouse' => $own] = $this->repWithWarehouse();
        $other = app(SalesRepresentativeService::class)->ensureWarehouse($this->representative());
        $main = $this->warehouse();
        $product = $this->product();
        foreach ([$own, $other, $main] as $warehouse) {
            $this->receiveStock($product, $warehouse, '10', '5');
        }

        Sanctum::actingAs($user);
        $balances = $this->getJson('/api/v1/inventory/balances')->assertOk()->json('data');
        $this->assertCount(1, $balances);
        $this->assertSame($own->ulid, $balances[0]['warehouse_id']);

        $movements = $this->getJson('/api/v1/inventory/movements')->assertOk()->json('data');
        $this->assertCount(1, $movements);
        $this->assertSame($own->ulid, $movements[0]['warehouse_id']);

        $this->getJson('/api/v1/inventory/balances?warehouse_id='.$main->ulid)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/master-data/warehouses')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->ulid);
        $this->getJson('/api/v1/master-data/warehouses/'.$main->ulid)->assertNotFound();
        $this->getJson('/api/v1/master-data/warehouses/'.$own->ulid)->assertOk();
    }

    public function test_a_representative_without_a_stock_account_sees_no_stock_at_all(): void
    {
        $user = $this->representativeUser(self::REP_PERMISSIONS);
        $main = $this->warehouse();
        $this->receiveStock($this->product(), $main, '10', '5');

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/inventory/balances')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/inventory/movements')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/master-data/warehouses')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_users_with_view_all_still_see_every_warehouse(): void
    {
        $this->actingWithPermissions(['inventory.view', 'inventory.view_all']);
        $product = $this->product();
        $this->receiveStock($product, $this->warehouse(), '10', '5');
        $this->receiveStock($product, $this->warehouse(), '4', '5');

        $this->getJson('/api/v1/inventory/balances')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_representative_can_only_bill_from_their_own_stock(): void
    {
        ['user' => $user, 'warehouse' => $own] = $this->repWithWarehouse();
        $main = $this->warehouse();
        $product = $this->product();
        $this->receiveStock($product, $own, '10', '5');
        $this->receiveStock($product, $main, '10', '5');
        $customer = $this->customer(['default_sales_representative_id' => (int) DB::table('sales_representatives')->where('user_id', $user->id)->value('id')]);

        Sanctum::actingAs($user);
        $payload = fn (Warehouse $warehouse): array => [
            'branch_id' => $this->branch->ulid, 'customer_id' => $customer->ulid, 'warehouse_id' => $warehouse->ulid,
            'sale_type' => 'cash', 'invoice_date' => '2026-12-05',
            'items' => [['product_id' => $product->ulid, 'unit_id' => DB::table('units_of_measure')->where('id', $product->base_unit_id)->value('ulid'), 'quantity' => '2']],
        ];

        $this->postJson('/api/v1/sales/invoices', $payload($main))->assertStatus(403)->assertJsonPath('error.code', 'WAREHOUSE_NOT_ALLOWED');
        $this->postJson('/api/v1/sales/invoices', $payload($own))->assertCreated();
    }

    public function test_a_representative_without_a_stock_account_cannot_bill(): void
    {
        $user = $this->representativeUser([...self::REP_PERMISSIONS]);
        $main = $this->warehouse();
        $product = $this->product();
        $this->receiveStock($product, $main, '10', '5');
        $customer = $this->customer(['default_sales_representative_id' => (int) DB::table('sales_representatives')->where('user_id', $user->id)->value('id')]);

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/sales/invoices', [
            'branch_id' => $this->branch->ulid, 'customer_id' => $customer->ulid, 'warehouse_id' => $main->ulid,
            'sale_type' => 'cash', 'invoice_date' => '2026-12-05',
            'items' => [['product_id' => $product->ulid, 'unit_id' => DB::table('units_of_measure')->where('id', $product->base_unit_id)->value('ulid'), 'quantity' => '1']],
        ])->assertStatus(403)->assertJsonPath('error.code', 'NO_REPRESENTATIVE_STOCK');
        $this->assertSame('10.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $main->id));
    }
}
