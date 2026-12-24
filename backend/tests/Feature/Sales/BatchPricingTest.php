<?php

namespace Tests\Feature\Sales;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class BatchPricingTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private SalesInvoiceService $invoices;

    private Product $product;

    private Warehouse $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->invoices = app(SalesInvoiceService::class);
        // The price list says 120; two batches were made at 100 and 110.
        $this->product = $this->product('120.0000');
        $this->store = $this->warehouse();
        $this->receiveBatch('10', '100', '2026-12-01');
        $this->receiveBatch('10', '110', '2026-12-02');
    }

    private function receiveBatch(string $quantity, string $price, string $date): void
    {
        app(InventoryLedgerService::class)->post('test_batch', random_int(1, PHP_INT_MAX >> 8), 'B', $date, [new StockMovementData(
            $this->product->id, $this->store->id, $this->store->defaultLocationId(), $quantity, MovementType::ProductionReceipt,
            (int) $this->product->base_unit_id, $quantity, unitCost: '50',
            salePrices: [['price_list_id' => (int) DB::table('price_lists')->where('code', 'RETAIL')->value('id'), 'unit_id' => (int) $this->product->base_unit_id, 'price' => $price]],
        )]);
    }

    private function draft(string $quantity, array $line = []): SalesInvoice
    {
        return $this->draftInvoice($this->customer(), $this->store, [['product' => $this->product, 'quantity' => $quantity] + $line], 'cash');
    }

    /** @return list<array{0: string, 1: string}> */
    private function lines(SalesInvoice $invoice): array
    {
        return $invoice->items()->orderBy('line_number')->get()->map(fn ($item): array => [(string) $item->quantity, (string) $item->unit_price])->all();
    }

    public function test_a_sale_across_two_batches_is_split_at_each_batch_price(): void
    {
        $invoice = $this->invoices->post($this->draft('15'));

        $this->assertSame([['10.0000', '100.0000'], ['5.0000', '110.0000']], $this->lines($invoice));
        $this->assertSame('1550.00', (string) $invoice->grand_total);
    }

    public function test_the_next_invoice_continues_where_the_last_one_stopped(): void
    {
        $this->invoices->post($this->draft('10'));

        $this->assertSame([['2.0000', '110.0000']], $this->lines($this->draft('2')));
    }

    public function test_a_draft_cannot_be_posted_after_its_batch_has_been_sold(): void
    {
        $waiting = $this->draft('5');
        $this->invoices->post($this->draft('10'));

        try {
            $this->invoices->post($waiting);
            $this->fail('A stale batch price was posted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('PRICE_CHANGED', $exception->errorCode);
        }
    }

    public function test_a_typed_price_is_charged_on_one_line(): void
    {
        $this->assertSame([['15.0000', '130.0000']], $this->lines($this->draft('15', ['unit_price' => '130'])));
    }
}
