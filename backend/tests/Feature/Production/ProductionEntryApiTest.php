<?php

namespace Tests\Feature\Production;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class ProductionEntryApiTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private const ALL_PERMISSIONS = ['production.view', 'production.create', 'production.post'];

    private Warehouse $store;

    private Product $sambol;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->store = $this->warehouse(['warehouse_type' => WarehouseType::FinishedGoods]);
        $this->sambol = $this->product(attributes: ['product_type' => ProductType::FinishedGood]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function draftPayload(array $overrides = []): array
    {
        return $overrides + [
            'warehouse_id' => $this->store->ulid,
            'production_date' => '2026-12-05',
            'batch_reference' => 'B1205-01',
            'items' => [['product_id' => $this->sambol->ulid, 'quantity' => '3520', 'unit_cost' => '12.50']],
        ];
    }

    public function test_draft_is_saved_with_public_references_and_does_not_move_stock(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);

        $response = $this->postJson('/api/v1/production/entries', $this->draftPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.total_cost', '44000.0000')
            ->assertJsonPath('data.batch_reference', 'B1205-01')
            ->assertJsonPath('data.warehouse.id', $this->store->ulid)
            ->assertJsonPath('data.items.0.product.id', $this->sambol->ulid);

        $this->assertMatchesRegularExpression('/^PE-/', $response->json('data.entry_number'));
        $this->assertArrayNotHasKey('warehouse_id', $response->json('data'), 'Internal ids must not leak.');
        $this->assertSame('0.0000', app(InventoryLedgerService::class)->availableQuantity($this->sambol->id, $this->store->id));
    }

    public function test_posting_receives_stock_at_cost_and_debits_inventory_against_work_in_progress(): void
    {
        $this->actingWithPermissions([...self::ALL_PERMISSIONS, 'inventory.view', 'inventory.view_all']);
        $draft = $this->postJson('/api/v1/production/entries', $this->draftPayload())->assertCreated();

        $this->postJson('/api/v1/production/entries/'.$draft->json('data.id').'/post')
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.total_cost', '44000.0000');

        $this->assertSame('3520.0000', app(InventoryLedgerService::class)->availableQuantity($this->sambol->id, $this->store->id));

        $journal = DB::table('journal_entries')->where('source_type', 'production_entry')->first();
        $this->assertNotNull($journal);
        $this->assertSame('manufacturing', $journal->journal_source);
        $this->assertSame('44000.00', $journal->total_debit);
        $this->assertSame($journal->total_debit, $journal->total_credit);
        $creditAccountId = DB::table('journal_entry_lines')->where('journal_entry_id', $journal->id)->where('credit', '>', 0)->value('account_id');
        $this->assertSame(
            (int) DB::table('account_mappings')->where('mapping_key', 'work_in_progress')->value('account_id'),
            (int) $creditAccountId,
        );

        $result = app(InventoryReconciliationService::class)->reconcile();
        $this->assertTrue($result['balanced'], json_encode($result));

        $this->getJson('/api/v1/inventory/movements?product_id='.$this->sambol->ulid)
            ->assertOk()
            ->assertJsonPath('data.0.movement_type', 'production_receipt')
            ->assertJsonPath('data.0.source_reference', $draft->json('data.entry_number'));
    }

    public function test_only_finished_and_semi_finished_goods_can_be_produced(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $material = $this->product(attributes: ['product_type' => ProductType::RawMaterial]);
        $semiFinished = $this->product(attributes: ['product_type' => ProductType::SemiFinished]);

        $this->postJson('/api/v1/production/entries', $this->draftPayload(['items' => [
            ['product_id' => $material->ulid, 'quantity' => '1', 'unit_cost' => '10'],
        ]]))->assertUnprocessable()->assertJsonPath('error.code', 'PRODUCT_TYPE_NOT_PRODUCIBLE');

        $this->postJson('/api/v1/production/entries', $this->draftPayload(['items' => [
            ['product_id' => $semiFinished->ulid, 'quantity' => '1', 'unit_cost' => '10'],
        ]]))->assertCreated();
    }

    public function test_raw_material_and_damaged_stores_cannot_receive_production(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);

        foreach ([WarehouseType::RawMaterial, WarehouseType::Damaged, WarehouseType::Representative] as $type) {
            $store = $this->warehouse(['warehouse_type' => $type]);

            $this->postJson('/api/v1/production/entries', $this->draftPayload(['warehouse_id' => $store->ulid]))
                ->assertUnprocessable()->assertJsonPath('error.code', 'WAREHOUSE_CANNOT_RECEIVE_PRODUCTION');
        }
    }

    public function test_a_posted_entry_cannot_be_posted_edited_or_cancelled_again(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $id = $this->postJson('/api/v1/production/entries', $this->draftPayload())->json('data.id');
        $this->postJson("/api/v1/production/entries/{$id}/post")->assertOk();

        $this->postJson("/api/v1/production/entries/{$id}/post")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_DRAFT');
        $this->putJson("/api/v1/production/entries/{$id}", $this->draftPayload())->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_DRAFT');
        $this->postJson("/api/v1/production/entries/{$id}/cancel", ['reason' => 'Late'])->assertStatus(409);
        $this->assertSame('3520.0000', app(InventoryLedgerService::class)->availableQuantity($this->sambol->id, $this->store->id));
    }

    public function test_updating_a_draft_replaces_its_lines_and_total(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $other = $this->product(attributes: ['product_type' => ProductType::FinishedGood]);
        $id = $this->postJson('/api/v1/production/entries', $this->draftPayload())->json('data.id');

        $this->putJson("/api/v1/production/entries/{$id}", $this->draftPayload(['items' => [
            ['product_id' => $other->ulid, 'quantity' => '10', 'unit_cost' => '150.50'],
        ]]))
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.product.id', $other->ulid)
            ->assertJsonPath('data.total_cost', '1505.0000');
    }

    public function test_a_cancelled_draft_cannot_be_posted(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $id = $this->postJson('/api/v1/production/entries', $this->draftPayload())->json('data.id');

        $this->postJson("/api/v1/production/entries/{$id}/cancel", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/production/entries/{$id}/post")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_DRAFT');
        $this->assertSame('0.0000', app(InventoryLedgerService::class)->availableQuantity($this->sambol->id, $this->store->id));
    }

    public function test_creating_and_posting_need_their_own_permissions(): void
    {
        $this->actingWithPermissions(['production.view']);
        $this->getJson('/api/v1/production/entries')->assertOk();
        $this->postJson('/api/v1/production/entries', $this->draftPayload())->assertForbidden();

        $this->actingWithPermissions(['production.view', 'production.create']);
        $id = $this->postJson('/api/v1/production/entries', $this->draftPayload())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/production/entries/{$id}/post")->assertForbidden();
    }

    public function test_batch_sale_prices_default_to_the_price_list_and_only_price_managers_change_them(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $retail = PriceList::query()->where('code', 'RETAIL')->firstOrFail();
        $line = ['product_id' => $this->sambol->ulid, 'quantity' => '10', 'unit_cost' => '12.50'];
        $priced = fn (string $price): array => $this->draftPayload(['items' => [$line + ['prices' => [['price_list_id' => $retail->ulid, 'price' => $price]]]]]);

        $draft = $this->postJson('/api/v1/production/entries', $this->draftPayload(['items' => [$line]]))->assertCreated();
        $current = $draft->json('data.items.0.prices.0.price');
        $this->assertNotNull($current);

        $this->postJson('/api/v1/production/entries', $priced('999'))
            ->assertForbidden()->assertJsonPath('error.code', 'PRICE_CHANGE_NOT_ALLOWED');

        $this->actingWithPermissions([...self::ALL_PERMISSIONS, 'pricing.manage']);
        $id = $draft->json('data.id');
        $this->putJson("/api/v1/production/entries/{$id}", $priced('999'))
            ->assertOk()->assertJsonPath('data.items.0.prices.0.price', '999.0000');

        // A later edit that does not mention prices keeps the batch price.
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $this->putJson("/api/v1/production/entries/{$id}", $this->draftPayload(['items' => [$line]]))
            ->assertOk()->assertJsonPath('data.items.0.prices.0.price', '999.0000');
    }

    public function test_list_filters_by_status_and_search(): void
    {
        $this->actingWithPermissions(self::ALL_PERMISSIONS);
        $posted = $this->postJson('/api/v1/production/entries', $this->draftPayload())->json('data.id');
        $this->postJson("/api/v1/production/entries/{$posted}/post")->assertOk();
        $this->postJson('/api/v1/production/entries', $this->draftPayload(['batch_reference' => 'XY-9']))->assertCreated();

        $this->getJson('/api/v1/production/entries?status=posted')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $posted)
            ->assertJsonPath('data.0.line_count', 1)->assertJsonMissingPath('data.0.items');
        $this->getJson('/api/v1/production/entries?search=XY-9')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/production/entries?sort=bogus')->assertUnprocessable();
    }
}
