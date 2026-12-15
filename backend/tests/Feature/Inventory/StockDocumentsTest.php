<?php

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Warehouses\Enums\WarehouseType;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class StockDocumentsTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    private function reasonId(string $code): int
    {
        return (int) DB::table('stock_adjustment_reasons')->where('code', $code)->value('id');
    }

    public function test_opening_stock_adjustment_posts_movements_and_a_balanced_journal_that_reconciles(): void
    {
        $this->actingWithPermissions(['inventory.adjust', 'inventory.adjust.post', 'inventory.view', 'inventory.reconcile']);
        $product = $this->product();
        $warehouse = $this->warehouse();

        $draft = $this->postJson('/api/v1/inventory/adjustments', [
            'branch_id' => $this->branch->id,
            'warehouse_id' => $warehouse->id,
            'stock_adjustment_reason_id' => $this->reasonId('OPENING'),
            'adjustment_date' => '2026-12-01',
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'direction' => 'in', 'quantity' => '200', 'unit_cost' => '45.50']],
        ])->assertCreated();

        $this->postJson('/api/v1/inventory/adjustments/'.$draft->json('data.id').'/post')->assertOk();

        $this->assertSame('200.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));

        $journal = DB::table('journal_entries')->where('source_type', 'stock_adjustment')->first();
        $this->assertNotNull($journal);
        $this->assertSame('9100.00', $journal->total_debit);
        $this->assertSame($journal->total_debit, $journal->total_credit);

        $result = app(InventoryReconciliationService::class)->reconcile();
        $this->assertTrue($result['balanced'], json_encode($result));
        $this->assertSame('0.00', $result['gl_difference']);

        $this->postJson('/api/v1/inventory/reconcile')->assertOk()->assertJsonPath('data.balanced', true);
    }

    public function test_decrease_adjustment_cannot_take_more_than_available(): void
    {
        $this->actingWithPermissions(['inventory.adjust', 'inventory.adjust.post']);
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '3', '10');

        $draft = $this->postJson('/api/v1/inventory/adjustments', [
            'branch_id' => $this->branch->id,
            'warehouse_id' => $warehouse->id,
            'stock_adjustment_reason_id' => $this->reasonId('DAMAGE'),
            'adjustment_date' => '2026-12-02',
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'direction' => 'out', 'quantity' => '4']],
        ])->assertCreated();

        $this->postJson('/api/v1/inventory/adjustments/'.$draft->json('data.id').'/post')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_representative_load_transfer_moves_quantity_and_exact_value(): void
    {
        $this->actingWithPermissions(['inventory.transfer']);
        $product = $this->product();
        $main = $this->warehouse();
        $representativeStore = $this->warehouse(['warehouse_type' => WarehouseType::Representative]);
        $this->receiveStock($product, $main, '3', '10.003333');

        $draft = $this->postJson('/api/v1/inventory/transfers', [
            'branch_id' => $this->branch->id,
            'source_warehouse_id' => $main->id,
            'destination_warehouse_id' => $representativeStore->id,
            'transfer_date' => '2026-12-02',
            'transfer_type' => 'representative_load',
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => '1']],
        ])->assertCreated();

        $this->postJson('/api/v1/inventory/transfers/'.$draft->json('data.id').'/post')->assertOk();

        $ledger = app(InventoryLedgerService::class);
        $this->assertSame('2.0000', $ledger->availableQuantity($product->id, $main->id));
        $this->assertSame('1.0000', $ledger->availableQuantity($product->id, $representativeStore->id));
        $this->assertSame('0.0000', (string) DB::table('stock_movements')->where('source_type', 'stock_transfer')->sum('total_cost'));
        $this->assertSame(0, DB::table('journal_entries')->where('source_type', 'stock_transfer')->count(), 'Same inventory account: no journal needed.');
    }
}
