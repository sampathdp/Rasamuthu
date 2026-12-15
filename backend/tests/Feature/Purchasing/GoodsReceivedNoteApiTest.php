<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Models\Product;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class GoodsReceivedNoteApiTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private const ALL_PERMISSIONS = ['purchasing.view', 'purchasing.create', 'purchasing.post'];

    private Supplier $supplier;

    private Warehouse $store;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->supplier = Supplier::factory()->create();
        $this->store = $this->warehouse(['warehouse_type' => WarehouseType::RawMaterial]);
        $this->rice = $this->product(attributes: ['product_type' => ProductType::RawMaterial]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function draftPayload(array $overrides = []): array
    {
        return $overrides + [
            'supplier_id' => $this->supplier->ulid,
            'warehouse_id' => $this->store->ulid,
            'received_date' => '2026-12-05',
            'supplier_delivery_reference' => 'DN-4471',
            'items' => [['product_id' => $this->rice->ulid, 'quantity' => '25', 'unit_cost' => '880.00']],
        ];
    }

    public function test_draft_is_saved_with_public_references_and_does_not_move_stock(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);

        $response = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.total_cost', '22000.0000')
            ->assertJsonPath('data.supplier.id', $this->supplier->ulid)
            ->assertJsonPath('data.warehouse.id', $this->store->ulid)
            ->assertJsonPath('data.items.0.product.id', $this->rice->ulid)
            ->assertJsonPath('data.items.0.unit.code', DB::table('units_of_measure')->where('id', $this->rice->base_unit_id)->value('code'));

        $this->assertMatchesRegularExpression('/^GRN-/', $response->json('data.grn_number'));
        $this->assertArrayNotHasKey('supplier_id', $response->json('data'), 'Internal ids must not leak.');
        $this->assertSame('0.0000', app(InventoryLedgerService::class)->availableQuantity($this->rice->id, $this->store->id));
    }

    public function test_posting_adds_stock_at_cost_and_books_inventory_against_goods_received_not_invoiced(): void
    {
        $this->actingWithPermissions([...self::ALL_PERMISSIONS, 'inventory.view', 'inventory.view_all']);
        $draft = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->assertCreated();

        $this->postJson('/api/v1/purchasing/grns/'.$draft->json('data.id').'/post')
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.total_cost', '22000.0000');

        $this->assertSame('25.0000', app(InventoryLedgerService::class)->availableQuantity($this->rice->id, $this->store->id));

        $journal = DB::table('journal_entries')->where('source_type', 'goods_received_note')->first();
        $this->assertNotNull($journal);
        $this->assertSame('22000.00', $journal->total_debit);
        $this->assertSame($journal->total_debit, $journal->total_credit);
        $creditAccountId = DB::table('journal_entry_lines')->where('journal_entry_id', $journal->id)->where('credit', '>', 0)->value('account_id');
        $this->assertSame(
            (int) DB::table('account_mappings')->where('mapping_key', 'goods_received_not_invoiced')->value('account_id'),
            (int) $creditAccountId,
        );

        $result = app(InventoryReconciliationService::class)->reconcile();
        $this->assertTrue($result['balanced'], json_encode($result));

        $this->getJson('/api/v1/inventory/movements?product_id='.$this->rice->ulid)
            ->assertOk()
            ->assertJsonPath('data.0.movement_type', 'purchase_receipt')
            ->assertJsonPath('data.0.product_id', $this->rice->ulid)
            ->assertJsonPath('data.0.source_reference', $draft->json('data.grn_number'));
    }

    public function test_a_posted_grn_cannot_be_posted_edited_or_cancelled_again(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $id = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->json('data.id');
        $this->postJson("/api/v1/purchasing/grns/{$id}/post")->assertOk();

        $this->postJson("/api/v1/purchasing/grns/{$id}/post")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_DRAFT');
        $this->putJson("/api/v1/purchasing/grns/{$id}", $this->draftPayload())->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_DRAFT');
        $this->postJson("/api/v1/purchasing/grns/{$id}/cancel", ['reason' => 'Late'])->assertStatus(409);
        $this->assertSame('25.0000', app(InventoryLedgerService::class)->availableQuantity($this->rice->id, $this->store->id));
    }

    public function test_updating_a_draft_replaces_its_lines_and_total(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $flour = $this->product(attributes: ['product_type' => ProductType::RawMaterial]);
        $id = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->json('data.id');

        $this->putJson("/api/v1/purchasing/grns/{$id}", $this->draftPayload(['items' => [
            ['product_id' => $flour->ulid, 'quantity' => '10', 'unit_cost' => '150.50'],
        ]]))
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.product.id', $flour->ulid)
            ->assertJsonPath('data.total_cost', '1505.0000');
    }

    public function test_a_cancelled_draft_cannot_be_posted(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $id = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->json('data.id');

        $this->postJson("/api/v1/purchasing/grns/{$id}/cancel", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/purchasing/grns/{$id}/post")->assertStatus(409);
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_invalid_lines_and_inactive_references_are_rejected(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $inactive = Supplier::factory()->create(['status' => 'inactive']);

        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload([
            'supplier_id' => $inactive->ulid,
            'items' => [
                ['product_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'quantity' => '1', 'unit_cost' => '1'],
                ['product_id' => $this->rice->ulid, 'quantity' => '-3', 'unit_cost' => '-1'],
            ],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['supplier_id', 'items.0.product_id', 'items.1.quantity', 'items.1.unit_cost'], 'error.details');
    }

    public function test_products_that_are_not_purchasable_cannot_be_received(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $service = $this->product(attributes: ['is_purchasable' => false]);

        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload(['items' => [
            ['product_id' => $service->ulid, 'quantity' => '1', 'unit_cost' => '10'],
        ]]))->assertUnprocessable()->assertJsonPath('error.code', 'PRODUCT_NOT_PURCHASABLE');
    }

    public function test_only_raw_and_packaging_materials_can_be_received(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $finished = $this->product(attributes: ['product_type' => ProductType::FinishedGood]);
        $packaging = $this->product(attributes: ['product_type' => ProductType::PackagingMaterial]);

        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload(['items' => [
            ['product_id' => $finished->ulid, 'quantity' => '1', 'unit_cost' => '10'],
        ]]))->assertUnprocessable()->assertJsonPath('error.code', 'PRODUCT_TYPE_NOT_RECEIVABLE');

        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload(['items' => [
            ['product_id' => $packaging->ulid, 'quantity' => '1', 'unit_cost' => '10'],
        ]]))->assertCreated();
    }

    public function test_finished_goods_warehouses_cannot_receive_purchases(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $finishedStore = $this->warehouse(['warehouse_type' => WarehouseType::FinishedGoods]);

        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload(['warehouse_id' => $finishedStore->ulid]))
            ->assertUnprocessable()->assertJsonPath('error.code', 'WAREHOUSE_CANNOT_RECEIVE_PURCHASES');
    }

    public function test_creating_and_posting_need_their_own_permissions(): void
    {
        $this->actingWithPermissions(['purchasing.view']);
        $this->getJson('/api/v1/purchasing/grns')->assertOk();
        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->assertForbidden();

        $this->actingWithPermissions(['purchasing.view', 'purchasing.create']);
        $id = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/purchasing/grns/{$id}/post")->assertForbidden();
    }

    public function test_list_filters_by_status_supplier_and_search(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $other = Supplier::factory()->create();
        $posted = $this->postJson('/api/v1/purchasing/grns', $this->draftPayload())->json('data.id');
        $this->postJson("/api/v1/purchasing/grns/{$posted}/post")->assertOk();
        $this->postJson('/api/v1/purchasing/grns', $this->draftPayload(['supplier_id' => $other->ulid, 'supplier_delivery_reference' => 'XY-9']))->assertCreated();

        $this->getJson('/api/v1/purchasing/grns?status=posted')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $posted)
            ->assertJsonPath('data.0.line_count', 1)->assertJsonMissingPath('data.0.items');
        $this->getJson('/api/v1/purchasing/grns?supplier_id='.$other->ulid)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/purchasing/grns?search=XY-9')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/purchasing/grns?sort=bogus')->assertUnprocessable();
    }
}
