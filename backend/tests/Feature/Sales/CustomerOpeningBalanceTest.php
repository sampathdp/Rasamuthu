<?php

namespace Tests\Feature\Sales;

use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class CustomerOpeningBalanceTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->customer = $this->customer();
    }

    public function test_debit_balance_posts_an_opening_invoice_that_receipts_settle(): void
    {
        $result = app(CustomerOpeningBalanceService::class)->post($this->customer, '17117.50', '2026-12-14');

        $this->assertSame('debit', $result['type']);
        $invoice = SalesInvoice::query()->where('invoice_number', $result['document_number'])->firstOrFail();
        $this->assertSame(CustomerOpeningBalanceService::INVOICE_TYPE, $invoice->invoice_type);
        $this->assertSame(DocumentStatus::Posted, $invoice->status);
        $this->assertSame('17117.50', (string) $invoice->balance_due);
        $this->assertSame('17117.50', $this->ledgerBalance('1200'));
        $this->assertSame('-17117.50', $this->ledgerBalance('3030'));

        $service = app(CustomerReceiptService::class);
        $receipt = $service->autoAllocate($service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-12-15',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '7117.50']],
        ])));

        $this->assertSame('7117.50', (string) $receipt->allocated_amount);
        $this->assertSame(PaymentStatus::Partial, $invoice->fresh()->payment_status);
        $this->assertSame('10000.00', (string) $invoice->fresh()->balance_due);
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_opening_invoice_can_be_reversed(): void
    {
        $result = app(CustomerOpeningBalanceService::class)->post($this->customer, '500', '2026-12-14');
        $invoice = SalesInvoice::query()->where('invoice_number', $result['document_number'])->firstOrFail();

        app(SalesInvoiceService::class)->reverse($invoice, 'Wrong amount');

        $this->assertSame('0.00', $this->ledgerBalance('1200'));
        $this->assertFalse(app(CustomerOpeningBalanceService::class)->hasOpeningBalance((int) $this->customer->id));
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_credit_balance_credits_the_customer_ledger(): void
    {
        $result = app(CustomerOpeningBalanceService::class)->post($this->customer, '-670', '2026-12-14');

        $this->assertSame('credit', $result['type']);
        $this->assertSame('-670.00', $this->ledgerBalance('1200'));
        $this->assertSame('670.00', $this->ledgerBalance('3030'));
        $this->assertSame(0, SalesInvoice::query()->where('customer_id', $this->customer->id)->count());
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_a_customer_gets_only_one_opening_balance(): void
    {
        $service = app(CustomerOpeningBalanceService::class);
        $service->post($this->customer, '100', '2026-12-14');

        try {
            $service->post($this->customer, '-50', '2026-12-14');
            $this->fail('A second opening balance was accepted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('OPENING_BALANCE_EXISTS', $exception->errorCode);
        }
    }

    public function test_command_imports_a_csv_and_skips_customers_already_done(): void
    {
        $other = $this->customer();
        $file = tempnam(sys_get_temp_dir(), 'ob');
        file_put_contents($file, "customer_code,amount\n{$this->customer->code},\"1,250.00\"\n{$other->code},-3\nNOPE,10\n");

        $this->artisan('erp:customer-opening-balances', ['file' => $file, '--date' => '2026-12-14'])->assertFailed();
        $this->artisan('erp:customer-opening-balances', ['file' => $file, '--date' => '2026-12-14'])->assertFailed();
        unlink($file);

        $this->assertSame('1247.00', $this->ledgerBalance('1200'));
        $this->assertSame(1, SalesInvoice::query()->where('invoice_type', CustomerOpeningBalanceService::INVOICE_TYPE)->count());
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }
}
