<?php

namespace Tests\Feature\Sales;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Decision BD-09: a cash sale is paid at the point of sale, so posting it records and
 * allocates a cash receipt; reversing it reverses that receipt.
 */
class CashSaleSettlementTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Product $item;

    private Warehouse $store;

    private SalesInvoiceService $invoices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->item = $this->product('100.0000');
        $this->store = $this->warehouse();
        $this->receiveStock($this->item, $this->store, '50', '60');
        $this->invoices = app(SalesInvoiceService::class);
    }

    public function test_posting_a_cash_invoice_settles_it_with_a_receipt_into_the_branch_cash_account(): void
    {
        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $this->store, [['product' => $this->item, 'quantity' => '3']], 'cash'));

        $this->assertSame(PaymentStatus::Paid, $invoice->payment_status);
        $this->assertSame('0.00', (string) $invoice->balance_due);
        $this->assertSame((string) $invoice->grand_total, (string) $invoice->amount_paid);

        $receipt = CustomerReceipt::query()->where('cash_sale_invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(DocumentStatus::Posted, $receipt->status);
        $this->assertSame((string) $invoice->grand_total, (string) $receipt->allocated_amount);
        $this->assertSame($this->cashAccountId(), (int) $receipt->payments()->value('cash_bank_account_id'));
        $this->assertSame($invoice->invoice_date->toDateString(), $receipt->receipt_date->toDateString());

        $this->assertSame('0.00', $this->ledgerBalance('1200'));
        $this->assertSame((string) $invoice->grand_total, $this->ledgerBalance('1010'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_a_representatives_cash_sale_goes_into_their_own_cash_float(): void
    {
        $representative = $this->representative();
        $float = $this->representativeCashAccountId($representative->id);

        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $this->store, [['product' => $this->item, 'quantity' => '1']], 'cash',
            ['sales_representative_id' => $representative->id]));

        $receipt = CustomerReceipt::query()->where('cash_sale_invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame($float, (int) $receipt->payments()->value('cash_bank_account_id'));
        $this->assertSame($representative->id, (int) $receipt->sales_representative_id);
    }

    public function test_goods_returned_with_a_cash_sale_are_deducted_before_it_is_collected(): void
    {
        $customer = $this->customer();

        $invoice = $this->invoices->post(
            $this->draftInvoice($customer, $this->store, [['product' => $this->item, 'quantity' => '3']], 'cash'),
            function (SalesInvoice $posted) use ($customer): void {
                app(SalesReturnService::class)->createWithoutInvoice($this->superAdministrator(), [
                    'customer' => $customer->ulid,
                    'warehouse_id' => $this->store->ulid,
                    'return_date' => $posted->invoice_date->toDateString(),
                    'items' => [['product_id' => $this->item->ulid, 'unit_code' => $this->item->baseUnit->code, 'quantity' => '1', 'stock_condition' => 'damaged']],
                ], $posted);
            },
        );

        $receipt = CustomerReceipt::query()->where('cash_sale_invoice_id', $invoice->id)->firstOrFail();
        $this->assertTrue((float) $invoice->amount_credited > 0);
        $this->assertSame(PaymentStatus::Paid, $invoice->payment_status);
        $this->assertSame('0.00', (string) $invoice->balance_due);
        $this->assertEqualsWithDelta((float) $invoice->grand_total - (float) $invoice->amount_credited, (float) $receipt->total_amount, 0.001);

        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.view', 'sales.invoices.view_all']));
        $this->getJson("/api/v1/sales/invoices/{$invoice->ulid}")->assertOk()
            ->assertJsonCount(1, 'data.returns')
            ->assertJsonPath('data.returns.0.product_code', $this->item->code)
            ->assertJsonPath('data.returns.0.line_total', (string) $invoice->amount_credited);
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_a_credit_invoice_stays_open(): void
    {
        $customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '50000.00', 'credit_days' => 30]);

        $invoice = $this->invoices->post($this->draftInvoice($customer, $this->store, [['product' => $this->item, 'quantity' => '2']], 'credit'));

        $this->assertSame(PaymentStatus::Unpaid, $invoice->payment_status);
        $this->assertSame(0, CustomerReceipt::query()->count());
    }

    public function test_reversing_a_cash_invoice_reverses_its_receipt_and_clears_every_account(): void
    {
        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $this->store, [['product' => $this->item, 'quantity' => '4']], 'cash'));

        $reversed = $this->invoices->reverse($invoice, 'Wrong customer');

        $this->assertSame(DocumentStatus::Reversed, $reversed->status);
        $this->assertSame(DocumentStatus::Reversed, CustomerReceipt::query()->where('cash_sale_invoice_id', $invoice->id)->firstOrFail()->status);
        foreach (['1010', '1200', '4010'] as $code) {
            $this->assertSame('0.00', $this->ledgerBalance($code), "Account {$code} not cleared.");
        }
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_without_a_cash_account_the_sale_still_posts_but_stays_unpaid_and_is_audited(): void
    {
        DB::table('cash_bank_accounts')->update(['is_active' => false]);

        $invoice = $this->invoices->post($this->draftInvoice($this->customer(), $this->store, [['product' => $this->item, 'quantity' => '1']], 'cash'));

        $this->assertSame(DocumentStatus::Posted, $invoice->status);
        $this->assertSame(PaymentStatus::Unpaid, $invoice->payment_status);
        $this->assertSame(0, CustomerReceipt::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'cash_sale_not_settled', 'auditable_id' => $invoice->id]);
        $this->assertSame('49.0000', app(InventoryLedgerService::class)->availableQuantity($this->item->id, $this->store->id));
    }
}
