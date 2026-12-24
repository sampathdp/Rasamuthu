<?php

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class OpeningStockImportTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private const URL = '/api/v1/inventory/opening-stock/import';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_rows_post_one_opening_adjustment_with_batch_prices(): void
    {
        $this->actingWithPermissions(['inventory.adjust', 'inventory.adjust.post', 'pricing.manage', 'inventory.costs.view']);
        $product = $this->product();
        $uncounted = $this->product();
        $warehouse = $this->warehouse();

        $this->postJson(self::URL, ['warehouse_id' => $warehouse->ulid, 'date' => '2026-12-01', 'rows' => [
            ['Product Code' => $product->code, 'Quantity' => 100, 'Unit Cost' => 45.5, 'Batch Reference' => 'OLD', 'price_retail' => 60],
            ['Product Code' => $product->code, 'Quantity' => 50, 'Unit Cost' => 48, 'Batch Reference' => 'NEW'],
            ['Product Code' => $uncounted->code, 'Quantity' => '', 'Unit Cost' => ''],
        ]])->assertCreated()->assertJsonPath('data.status', 'posted')->assertJsonCount(2, 'data.items');

        $this->assertSame('150.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame(['OLD', 'NEW'], DB::table('stock_layers')->orderBy('id')->pluck('batch_reference')->all());
        $this->assertSame('60.0000', DB::table('stock_layer_prices')->value('price'));
        $this->assertSame('6950.00', DB::table('journal_entries')->where('source_type', 'stock_adjustment')->value('total_debit'));
        $this->assertSame('0.00', app(InventoryReconciliationService::class)->reconcile()['gl_difference']);
    }

    public function test_a_bad_row_writes_nothing_and_a_second_import_is_refused(): void
    {
        $this->actingWithPermissions(['inventory.adjust', 'inventory.adjust.post']);
        $product = $this->product();
        $warehouse = $this->warehouse();
        $good = ['product_code' => $product->code, 'quantity' => 10, 'unit_cost' => 5];
        $body = ['warehouse_id' => $warehouse->ulid, 'date' => '2026-12-01'];

        $this->postJson(self::URL, $body + ['rows' => [$good, ['product_code' => 'NOPE', 'quantity' => 1, 'unit_cost' => 1]]])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IMPORT_FAILED')
            ->assertJsonPath('error.details.rows.0.row', 3);
        $this->assertSame(0, DB::table('stock_adjustments')->count());

        $this->postJson(self::URL, $body + ['rows' => [$good]])->assertCreated();
        $this->postJson(self::URL, $body + ['rows' => [$good]])->assertStatus(422)->assertJsonPath('error.code', 'IMPORT_FAILED');
        $this->assertSame('10.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
    }
}
