<?php

namespace Tests\Feature\Inventory;

use App\Modules\Warehouses\Enums\WarehouseType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class StockDashboardTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_the_dashboard_shows_main_stock_representative_stock_and_the_days_movements(): void
    {
        $main = $this->warehouse();
        $damaged = $this->warehouse(['warehouse_type' => WarehouseType::Damaged, 'is_sellable_stock' => false]);
        $product = $this->product();
        $this->receiveStock($product, $main, '500', '40');

        $rep = $this->representativeUser(['inventory.view', 'master_data.customers.view', 'sales.invoices.view', 'sales.invoices.create', 'sales.invoices.post']);
        $ownWarehouse = $this->ownWarehouseOf($rep);
        $customer = $this->customer(['default_sales_representative_id' => (int) DB::table('sales_representatives')->where('user_id', $rep->id)->value('id')]);

        $sheet = fn (string $type, int $warehouseId, string $quantity, array $extra = []) => $this->postJson('/api/v1/inventory/loading-sheets', $extra + [
            'type' => $type, 'sales_representative_id' => $ownWarehouse->sales_representative_id, 'warehouse_id' => $warehouseId, 'transfer_date' => '2026-12-05', 'issue' => true,
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => $quantity]],
        ])->assertCreated();

        $this->actingWithPermissions(['inventory.transfer']);
        $sheet('load', $main->id, '12');

        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/sales/invoices', [
            'branch_id' => $this->branch->id, 'customer_id' => $customer->id, 'warehouse_id' => $ownWarehouse->id,
            'sale_type' => 'cash', 'invoice_date' => '2026-12-05', 'post' => true,
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => '5']],
        ])->assertCreated();

        $this->actingWithPermissions(['inventory.transfer']);
        $sheet('return', $main->id, '2');
        $sheet('damage', $damaged->id, '1', ['reason' => 'Leaking']);

        $this->actingWithPermissions(['inventory.view', 'inventory.view_all']);
        $data = $this->getJson('/api/v1/inventory/dashboard?date_from=2026-12-05&date_to=2026-12-05')->assertOk()->json('data');

        $this->assertSame('490.0000', $data['main']['total_quantity']);
        $this->assertArrayNotHasKey('stock_value', $data['main'], 'Costs need inventory.costs.view.');
        $this->assertSame('1.0000', $data['damaged_stock']['total_quantity']);
        $this->assertSame(['load' => 1, 'return' => 1, 'damage' => 1], $data['transfers']['by_type']);

        $this->assertCount(1, $data['representatives']);
        $repRow = $data['representatives'][0];
        $this->assertSame('12.0000', $repRow['loaded_quantity']);
        $this->assertSame('2.0000', $repRow['returned_quantity']);
        $this->assertSame('1.0000', $repRow['damaged_quantity']);
        $this->assertSame('5.0000', $repRow['sold_quantity']);
        $this->assertSame('4.0000', $repRow['remaining_quantity']);
        $this->assertSame(1, $repRow['invoice_count']);
        $this->assertNotNull($repRow['sales_representative']['name']);

        $this->getJson('/api/v1/inventory/dashboard?date_from=2026-12-06')->assertOk()
            ->assertJsonPath('data.representatives.0.loaded_quantity', '0.0000')
            ->assertJsonPath('data.representatives.0.remaining_quantity', '4.0000');
    }

    public function test_a_representative_cannot_open_the_dashboard(): void
    {
        $rep = $this->representativeUser(['inventory.view']);
        Sanctum::actingAs($rep);

        $this->getJson('/api/v1/inventory/dashboard')->assertForbidden();
    }

    public function test_cost_fields_appear_for_users_with_the_cost_permission(): void
    {
        $this->receiveStock($this->product(), $this->warehouse(), '10', '5');
        $this->actingWithPermissions(['inventory.view', 'inventory.view_all', 'inventory.costs.view']);

        $this->getJson('/api/v1/inventory/dashboard')->assertOk()->assertJsonPath('data.main.stock_value', '50.0000');
    }
}
