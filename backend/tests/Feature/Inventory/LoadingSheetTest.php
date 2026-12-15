<?php

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class LoadingSheetTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const REP_PERMISSIONS = ['inventory.view', 'inventory.loading_sheets.confirm', 'master_data.products.view'];

    private Warehouse $main;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->main = $this->warehouse();
        $this->product = $this->product();
        $this->receiveStock($this->product, $this->main, '500', '40');
    }

    private function qty(Warehouse $warehouse): string
    {
        return app(InventoryLedgerService::class)->availableQuantity($this->product->id, $warehouse->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $type, int $vehicleId, int $warehouseId, string $quantity, array $extra = []): array
    {
        return $extra + [
            'type' => $type, 'vehicle_id' => $vehicleId, 'warehouse_id' => $warehouseId, 'transfer_date' => '2026-12-05',
            'items' => [['product_id' => $this->product->id, 'unit_id' => $this->product->base_unit_id, 'quantity' => $quantity]],
        ];
    }

    private function assignedVehicle(): array
    {
        $user = $this->representativeUser(self::REP_PERMISSIONS);
        $warehouse = $this->assignVehicleTo($user);

        return [$user, $warehouse->vehicle_id, $warehouse];
    }

    public function test_issuing_a_load_moves_stock_from_main_to_the_vehicle_and_records_the_sheet(): void
    {
        [$rep, $vehicleId, $vehicleWarehouse] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.view', 'inventory.view_all', 'inventory.transfer']);

        $response = $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '12', ['issue' => true]))
            ->assertCreated()
            ->assertJsonPath('data.type', 'load')
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.confirmation_status', 'pending')
            ->assertJsonPath('data.destination_warehouse.id', $vehicleWarehouse->ulid)
            ->assertJsonPath('data.items.0.quantity', '12.0000');

        $this->assertMatchesRegularExpression('/^LS-2026-\d{6}$/', $response->json('data.sheet_number'));
        $this->assertSame('488.0000', $this->qty($this->main));
        $this->assertSame('12.0000', $this->qty($vehicleWarehouse));
        $this->assertSame(DB::table('sales_representatives')->where('user_id', $rep->id)->value('name'), $response->json('data.sales_representative.name'));
        $this->assertNotNull($response->json('data.sales_representative.id'));
        $this->assertNotNull($response->json('data.issued_by.name'));
        $this->assertTrue(app(InventoryReconciliationService::class)->reconcile()['ledger_matches_projections']);
    }

    public function test_a_draft_sheet_moves_nothing_until_issued_and_cannot_be_issued_twice(): void
    {
        [, $vehicleId, $vehicleWarehouse] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.view', 'inventory.view_all', 'inventory.transfer']);

        $id = $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '30'))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.confirmation_status', null)->json('data.id');
        $this->assertSame('500.0000', $this->qty($this->main));

        $this->postJson("/api/v1/inventory/loading-sheets/{$id}/issue")->assertOk()->assertJsonPath('data.confirmation_status', 'pending');
        $this->assertSame('470.0000', $this->qty($this->main));
        $this->assertSame('30.0000', $this->qty($vehicleWarehouse));

        $this->postJson("/api/v1/inventory/loading-sheets/{$id}/issue")->assertStatus(409);
        $this->assertSame('470.0000', $this->qty($this->main));
    }

    public function test_a_load_larger_than_main_stock_is_refused_and_writes_nothing(): void
    {
        [, $vehicleId, $vehicleWarehouse] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.transfer']);

        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '501', ['issue' => true]))
            ->assertStatus(422)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

        $this->assertSame('500.0000', $this->qty($this->main));
        $this->assertSame('0.0000', $this->qty($vehicleWarehouse));
        $this->assertSame(0, DB::table('stock_transfers')->whereNotNull('loading_sheet_number')->count());
    }

    public function test_a_vehicle_without_a_representative_cannot_be_loaded(): void
    {
        $vehicle = $this->vehicle();
        $this->actingWithPermissions(['inventory.transfer']);

        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicle->id, $this->main->id, '5'))
            ->assertStatus(409)->assertJsonPath('error.code', 'VEHICLE_NOT_ASSIGNED');
    }

    public function test_the_representative_confirms_receipt_once_and_stock_is_unchanged(): void
    {
        [$rep, $vehicleId, $vehicleWarehouse] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.transfer']);
        $id = $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '10', ['issue' => true]))->json('data.id');

        Sanctum::actingAs($rep);
        $this->postJson("/api/v1/inventory/loading-sheets/{$id}/confirm")
            ->assertOk()->assertJsonPath('data.confirmation_status', 'confirmed')->assertJsonPath('data.received_by.name', $rep->name);
        $this->assertSame('10.0000', $this->qty($vehicleWarehouse));
        $this->assertSame('490.0000', $this->qty($this->main));

        $this->postJson("/api/v1/inventory/loading-sheets/{$id}/confirm")->assertStatus(409)->assertJsonPath('error.code', 'SHEET_ALREADY_CONFIRMED');
    }

    public function test_another_representative_cannot_see_or_confirm_the_sheet(): void
    {
        [, $vehicleId] = $this->assignedVehicle();
        [$otherRep] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.transfer']);
        $id = $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '10', ['issue' => true]))->json('data.id');

        Sanctum::actingAs($otherRep);
        $this->getJson('/api/v1/inventory/loading-sheets')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/inventory/loading-sheets/{$id}")->assertNotFound();
        $this->postJson("/api/v1/inventory/loading-sheets/{$id}/confirm")->assertNotFound();
        $this->assertSame('pending', DB::table('stock_transfers')->where('ulid', $id)->value('confirmation_status'));
    }

    public function test_a_representative_lists_only_their_own_sheets_and_cannot_create_one(): void
    {
        [$rep, $vehicleId] = $this->assignedVehicle();
        [, $otherVehicleId] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.transfer']);
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '4', ['issue' => true]))->assertCreated();
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $otherVehicleId, $this->main->id, '6', ['issue' => true]))->assertCreated();

        Sanctum::actingAs($rep);
        $this->getJson('/api/v1/inventory/loading-sheets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.items.0', null);
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '1'))->assertForbidden();
    }

    public function test_a_return_moves_stock_back_to_main_and_damage_goes_to_the_damaged_warehouse(): void
    {
        [, $vehicleId, $vehicleWarehouse] = $this->assignedVehicle();
        $damaged = $this->warehouse(['warehouse_type' => WarehouseType::Damaged, 'is_sellable_stock' => false]);
        $this->actingWithPermissions(['inventory.transfer']);
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '20', ['issue' => true]))->assertCreated();

        $return = $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('return', $vehicleId, $this->main->id, '5', ['issue' => true]))
            ->assertCreated()->assertJsonPath('data.type', 'return')->assertJsonPath('data.confirmation_status', 'confirmed');
        $this->assertMatchesRegularExpression('/^VRT-2026-\d{6}$/', $return->json('data.sheet_number'));
        $this->assertSame('485.0000', $this->qty($this->main));
        $this->assertSame('15.0000', $this->qty($vehicleWarehouse));

        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('damage', $vehicleId, $damaged->id, '3', ['issue' => true]))
            ->assertUnprocessable();
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('damage', $vehicleId, $this->main->id, '3', ['issue' => true, 'reason' => 'Broken bottles']))
            ->assertStatus(422)->assertJsonPath('error.code', 'NOT_A_DAMAGED_WAREHOUSE');

        $damage = $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('damage', $vehicleId, $damaged->id, '3', ['issue' => true, 'reason' => 'Broken bottles']))
            ->assertCreated()->assertJsonPath('data.type', 'damage')->assertJsonPath('data.reason', 'Broken bottles');
        $this->assertMatchesRegularExpression('/^VDM-2026-\d{6}$/', $damage->json('data.sheet_number'));
        $this->assertSame('12.0000', $this->qty($vehicleWarehouse));
        $this->assertSame('3.0000', $this->qty($damaged));

        $this->assertSame('500.0000', bcadd(bcadd($this->qty($this->main), $this->qty($vehicleWarehouse), 4), $this->qty($damaged), 4), 'Total company stock is unchanged by moves.');
        $this->assertTrue(app(InventoryReconciliationService::class)->reconcile()['ledger_matches_projections']);
    }

    public function test_a_return_larger_than_the_vehicle_stock_is_refused(): void
    {
        [, $vehicleId, $vehicleWarehouse] = $this->assignedVehicle();
        $this->actingWithPermissions(['inventory.transfer']);
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleId, $this->main->id, '5', ['issue' => true]))->assertCreated();

        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('return', $vehicleId, $this->main->id, '6', ['issue' => true]))
            ->assertStatus(422)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        $this->assertSame('5.0000', $this->qty($vehicleWarehouse));
    }

    public function test_a_representative_sale_after_loading_reduces_only_the_vehicle_stock_and_is_in_the_movement_history(): void
    {
        $rep = $this->representativeUser(['inventory.view', 'master_data.customers.view', 'sales.invoices.view', 'sales.invoices.create', 'sales.invoices.post']);
        $vehicleWarehouse = $this->assignVehicleTo($rep);
        $this->actingWithPermissions(['inventory.transfer']);
        $this->postJson('/api/v1/inventory/loading-sheets', $this->payload('load', $vehicleWarehouse->vehicle_id, $this->main->id, '12', ['issue' => true]))->assertCreated();
        $customer = $this->customer(['default_sales_representative_id' => (int) DB::table('sales_representatives')->where('user_id', $rep->id)->value('id')]);

        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/sales/invoices', [
            'branch_id' => $this->branch->id, 'customer_id' => $customer->id, 'warehouse_id' => $vehicleWarehouse->id,
            'sale_type' => 'cash', 'invoice_date' => '2026-12-06', 'post' => true,
            'items' => [['product_id' => $this->product->id, 'unit_id' => $this->product->base_unit_id, 'quantity' => '5']],
        ])->assertCreated()->assertJsonPath('data.status', 'posted');

        $this->assertSame('7.0000', $this->qty($vehicleWarehouse));
        $this->assertSame('488.0000', $this->qty($this->main));

        $types = collect($this->getJson('/api/v1/inventory/movements')->assertOk()->json('data'))->pluck('movement_type')->all();
        $this->assertEqualsCanonicalizing(['transfer_in', 'sales_issue'], $types);
    }
}
