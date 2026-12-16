<?php

namespace Tests\Feature\Sales;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesReturnPostingTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_sellable_return_restocks_credits_the_customer_and_keeps_books_balanced(): void
    {
        $this->standardTaxRate('VAT', '10.0000', '2026-01-01');
        $product = $this->product('150.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '90.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']]));

        $return = app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '4', 'stock_condition' => 'sellable']],
        ]);

        $this->assertSame(DocumentStatus::Posted, $return->status);
        $this->assertSame('600.00', (string) $return->net_total);
        $this->assertSame('60.00', (string) $return->tax_total);
        $this->assertSame('660.00', (string) $return->grand_total);
        $this->assertSame('94.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame('990.00', $this->ledgerBalance('1200'));
        $this->assertSame('540.00', $this->ledgerBalance('5010'));
        $this->assertSame('660.00', (string) $invoice->refresh()->amount_credited);
        $this->assertSame('990.00', (string) $invoice->balance_due);
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_damaged_return_credits_the_customer_without_restocking(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '50', '60.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '5']]));

        app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '2', 'stock_condition' => 'damaged']],
        ]);

        $this->assertSame('45.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame('300.00', $this->ledgerBalance('5010'));
        $this->assertAllJournalsBalanced();
    }

    public function test_return_without_invoice_credits_the_customer_and_restocks(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer();
        $this->receiveStock($product, $warehouse, '10', '60.00');
        $user = $this->superAdministrator();
        $this->actingAs($user);

        $return = app(SalesReturnService::class)->createWithoutInvoice($user, [
            'customer' => $customer->ulid,
            'warehouse_id' => $warehouse->ulid,
            'return_date' => '2026-12-10',
            'items' => [['product_id' => $product->ulid, 'unit_code' => DB::table('units_of_measure')->where('id', $product->base_unit_id)->value('code'), 'quantity' => '2', 'stock_condition' => 'sellable']],
        ]);

        $this->assertSame(DocumentStatus::Posted, $return->status);
        $this->assertNull($return->sales_invoice_id);
        $this->assertSame('200.00', (string) $return->grand_total);
        $this->assertSame('12.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame('-200.00', $this->ledgerBalance('1200'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_cannot_return_more_than_was_invoiced(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '50', '60.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '5']]));
        $service = app(SalesReturnService::class);
        $service->createAndPost(['invoice_id' => $invoice->id, 'return_date' => '2026-12-10', 'items' => [['line_number' => 1, 'quantity' => '3', 'stock_condition' => 'sellable']]]);

        $this->expectException(BusinessRuleException::class);
        $service->createAndPost(['invoice_id' => $invoice->id, 'return_date' => '2026-12-11', 'items' => [['line_number' => 1, 'quantity' => '3', 'stock_condition' => 'sellable']]]);
    }
}
