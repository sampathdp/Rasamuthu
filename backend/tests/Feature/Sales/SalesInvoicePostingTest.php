<?php

namespace Tests\Feature\Sales;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Services\SalesInvoiceService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SalesInvoicePostingTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private SalesInvoiceService $invoices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->invoices = app(SalesInvoiceService::class);
    }

    public function test_credit_invoice_posts_stock_revenue_tax_cogs_and_customer_ledger(): void
    {
        $this->standardTaxRate('VAT', '10.0000', '2026-01-01');
        $product = $this->product('150.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '90.00');

        $draft = $this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10', 'discount_percent' => '10']]);

        $this->assertSame('1500.00', (string) $draft->gross_total);
        $this->assertSame('1350.00', (string) $draft->net_total);
        $this->assertSame('135.00', (string) $draft->tax_total);
        $this->assertSame('1485.00', (string) $draft->grand_total);
        $this->assertSame('2027-01-04', $draft->due_date->toDateString());

        $invoice = $this->invoices->post($draft);

        $this->assertSame(DocumentStatus::Posted, $invoice->status);
        $this->assertSame('90.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));

        $this->assertSame('1485.00', $this->ledgerBalance('1200'));
        $this->assertSame('150.00', $this->ledgerBalance('4030'));
        $this->assertSame('-1500.00', $this->ledgerBalance('4010'));
        $this->assertSame('-135.00', $this->ledgerBalance('2100'));
        $this->assertSame('900.00', $this->ledgerBalance('5010'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();

        $this->assertSame(1, DB::table('tax_transactions')->where('source_type', 'sales_invoice')->count());
        $this->assertSame('135.00', (string) DB::table('tax_transactions')->sum('tax_amount'));
        $this->assertSame('10.0000', (string) DB::table('sales_invoice_item_taxes')->value('rate'));
    }

    public function test_posting_twice_is_rejected(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');
        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '1']], 'cash'));

        try {
            $this->invoices->post($invoice);
            $this->fail('Invoice posted twice.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('DOCUMENT_NOT_DRAFT', $exception->errorCode);
        }
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'sales_invoice')->count());
    }

    public function test_insufficient_stock_rolls_back_the_whole_posting(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '2', '50');
        $draft = $this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '3']], 'cash');

        try {
            $this->invoices->post($draft);
            $this->fail('Sold more than available.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('INSUFFICIENT_STOCK', $exception->errorCode);
        }

        $this->assertSame(DocumentStatus::Draft, $draft->fresh()->status);
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0, DB::table('customer_ledger_entries')->count());
    }

    public function test_credit_rules_are_enforced(): void
    {
        $product = $this->product('1000.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '100', '500');

        $cashOnly = $this->customer();
        try {
            $this->invoices->post($this->draftInvoice($cashOnly, $warehouse, [['product' => $product, 'quantity' => '1']], 'credit'));
            $this->fail('Credit sale to cash-only customer.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('CREDIT_NOT_ALLOWED', $exception->errorCode);
        }

        $limited = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '2500.00', 'credit_days' => 14]);
        $this->invoices->post($this->draftInvoice($limited, $warehouse, [['product' => $product, 'quantity' => '2']]));
        try {
            $this->invoices->post($this->draftInvoice($limited, $warehouse, [['product' => $product, 'quantity' => '1']]));
            $this->fail('Credit limit exceeded.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('CREDIT_LIMIT_EXCEEDED', $exception->errorCode);
        }
    }

    public function test_free_issue_lines_cost_free_issue_expense_not_revenue(): void
    {
        $product = $this->product('80.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '50', '40');

        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $warehouse, [
            ['product' => $product, 'quantity' => '12'],
            ['product' => $product, 'quantity' => '1', 'is_free_issue' => true],
        ], 'cash'));

        $this->assertSame('960.00', (string) $invoice->grand_total);
        $this->assertSame('-960.00', $this->ledgerBalance('4010'));
        $this->assertSame('480.00', $this->ledgerBalance('5010'));
        $this->assertSame('40.00', $this->ledgerBalance('6050'));
        $this->assertAllJournalsBalanced();
    }

    public function test_reversal_restores_stock_and_nets_every_account_to_zero(): void
    {
        $this->standardTaxRate('VAT', '18.0000', '2026-01-01');
        $product = $this->product('99.9900', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '20', '33.333333');
        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '7']], 'cash'));

        $reversed = $this->invoices->reverse($invoice, 'Customer refused delivery');

        $this->assertSame(DocumentStatus::Reversed, $reversed->status);
        $this->assertSame('20.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        foreach (['1200', '4010', '2100', '5010', '1300'] as $code) {
            $this->assertSame('0.00', $this->ledgerBalance($code), "Account {$code} not cleared.");
        }
        $this->assertSame('0.00', (string) DB::table('tax_transactions')->sum('tax_amount'));
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_web_prices_below_minimum_are_rejected(): void
    {
        $product = $this->product('100.0000');
        DB::table('product_prices')->where('product_id', $product->id)->update(['minimum_price' => '90.0000']);

        $this->expectException(BusinessRuleException::class);
        $this->draftInvoice($this->customer(), $this->warehouse(), [['product' => $product, 'quantity' => '1', 'unit_price' => '80.0000']], 'cash', ['origin' => 'web']);
    }
}
