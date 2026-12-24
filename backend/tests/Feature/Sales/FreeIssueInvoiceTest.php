<?php

namespace Tests\Feature\Sales;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\FreeIssueScheme;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class FreeIssueInvoiceTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Product $product;

    private Warehouse $store;

    private Customer $buyer;

    private FreeIssueScheme $scheme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->product = $this->product('100.0000');
        $this->store = $this->warehouse();
        $this->buyer = $this->customer();
        $this->receiveStock($this->product, $this->store, '100', '50');
        $this->scheme = FreeIssueScheme::query()->create([
            'code' => 'FI-TEST', 'name' => 'Buy 10 get 1', 'product_id' => $this->product->id, 'free_product_id' => $this->product->id,
            'buy_base_quantity' => '10', 'free_base_quantity' => '1', 'valid_from' => '2026-01-01', 'is_active' => true,
        ]);
    }

    public function test_the_api_previews_and_adds_scheme_lines_without_the_free_issue_permission(): void
    {
        $this->actingWithPermissions(['sales.invoices.create', 'sales.invoices.view', 'sales.invoices.view_all', 'master_data.customers.view_all']);
        $unit = DB::table('units_of_measure')->where('id', $this->product->base_unit_id)->value('ulid');
        $body = [
            'branch_id' => $this->branch->ulid, 'customer_id' => $this->buyer->ulid, 'warehouse_id' => $this->store->ulid,
            'sale_type' => 'cash', 'invoice_date' => '2026-12-05',
            'items' => [['product_id' => $this->product->ulid, 'unit_id' => $unit, 'quantity' => '20']],
        ];

        $this->postJson('/api/v1/sales/invoices/price-preview', $body)->assertOk()
            ->assertJsonPath('data.free_issues.0.product_id', $this->product->ulid)
            ->assertJsonPath('data.free_issues.0.quantity', '2.0000');

        $this->postJson('/api/v1/sales/invoices', $body)->assertCreated()
            ->assertJsonPath('data.items.1.is_free_issue', true)
            ->assertJsonPath('data.items.1.is_scheme_free_issue', true)
            ->assertJsonPath('data.items.1.quantity', '2.0000');

        $body['items'][] = ['product_id' => $this->product->ulid, 'unit_id' => $unit, 'quantity' => '1', 'is_free_issue' => true];
        $this->postJson('/api/v1/sales/invoices', $body)->assertStatus(403)->assertJsonPath('error.code', 'FREE_ISSUE_NOT_ALLOWED');
    }

    public function test_a_return_takes_back_the_value_of_free_goods_no_longer_earned(): void
    {
        $this->actingWithPermissions(['sales.returns.create']);
        $invoice = app(SalesInvoiceService::class)->post($this->draft([['product' => $this->product, 'quantity' => '10']]));
        $give = fn (int $line, string $quantity) => app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id, 'return_date' => '2026-12-06',
            'items' => [['line_number' => $line, 'quantity' => $quantity, 'stock_condition' => 'sellable']],
        ]);

        // 5 returned at 100 each, less the free one that 5 kept no longer earn.
        $first = $give(1, '5');
        $this->assertSame('400.00', (string) $first->grand_total);
        $this->assertSame('100.00', (string) $first->items()->value('free_issue_deduction'));

        // Already deducted once: no second deduction.
        $this->assertSame('100.00', (string) $give(1, '1')->grand_total);

        // The free piece comes back after all, so its value is given back.
        $this->assertSame('100.00', (string) $give(2, '1')->grand_total);
        $this->assertSame('400.00', (string) $give(1, '4')->grand_total);
        $this->assertSame('0.00', (string) $invoice->refresh()->balance_due);
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    /** @param list<array<string, mixed>> $lines */
    private function draft(array $lines, bool $apply = true): SalesInvoice
    {
        return $this->draftInvoice($this->buyer, $this->store, $lines, 'cash', ['apply_free_issues' => $apply]);
    }

    /** @return list<array{0: string, 1: bool}> */
    private function lines(SalesInvoice $invoice): array
    {
        return $invoice->items()->orderBy('line_number')->get()->map(fn ($item): array => [(string) $item->quantity, $item->is_free_issue])->all();
    }

    public function test_every_full_buy_quantity_earns_free_goods(): void
    {
        $this->assertSame([['9.0000', false]], $this->lines($this->draft([['product' => $this->product, 'quantity' => '9']])));
        $this->assertSame([['10.0000', false], ['1.0000', true]], $this->lines($this->draft([['product' => $this->product, 'quantity' => '10']])));
        $this->assertSame([['25.0000', false], ['2.0000', true]], $this->lines($this->draft([['product' => $this->product, 'quantity' => '25']])));
    }

    public function test_separate_lines_are_counted_together_and_the_free_goods_are_posted_at_no_charge(): void
    {
        $invoice = app(SalesInvoiceService::class)->post($this->draft([
            ['product' => $this->product, 'quantity' => '6'],
            ['product' => $this->product, 'quantity' => '4'],
        ]));

        $this->assertSame([['6.0000', false], ['4.0000', false], ['1.0000', true]], $this->lines($invoice));
        $this->assertSame('1000.00', (string) $invoice->grand_total);
        $this->assertSame('550.00', (string) $invoice->cost_total);
        $this->assertAllJournalsBalanced();
    }

    public function test_an_expired_rule_gives_nothing(): void
    {
        $this->scheme->update(['valid_to' => '2026-01-31']);

        $this->assertSame([['10.0000', false]], $this->lines($this->draft([['product' => $this->product, 'quantity' => '10']])));
    }

    public function test_scheme_lines_sent_back_are_worked_out_again(): void
    {
        $invoice = $this->draft([
            ['product' => $this->product, 'quantity' => '10'],
            ['product' => $this->product, 'quantity' => '7', 'is_free_issue' => true, 'free_issue_scheme_id' => $this->scheme->id],
        ]);

        $this->assertSame([['10.0000', false], ['1.0000', true]], $this->lines($invoice));
    }

    public function test_without_applying_no_line_is_added_and_an_unearned_one_is_refused(): void
    {
        $this->assertSame([['10.0000', false]], $this->lines($this->draft([['product' => $this->product, 'quantity' => '10']], false)));

        try {
            $this->draft([
                ['product' => $this->product, 'quantity' => '10'],
                ['product' => $this->product, 'quantity' => '2', 'is_free_issue' => true, 'free_issue_scheme_id' => $this->scheme->id],
            ], false);
            $this->fail('An unearned free issue was accepted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('FREE_ISSUE_NOT_EARNED', $exception->errorCode);
        }
    }
}
