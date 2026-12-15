<?php

namespace Tests\Feature\Sales;

use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Sales\Models\SalesInvoice;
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

    public function test_debit_balance_posts_ledger_and_journal_without_an_invoice(): void
    {
        $result = app(CustomerOpeningBalanceService::class)->post($this->customer, '17117.50', '2026-12-14');

        $this->assertSame('debit', $result['type']);
        $this->assertSame(0, SalesInvoice::query()->where('customer_id', $this->customer->id)->count());
        $this->assertSame('17117.50', $this->ledgerBalance('1200'));
        $this->assertSame('-17117.50', $this->ledgerBalance('3030'));
        $this->assertSame('17117.50', app(CustomerLedgerService::class)->balance((int) $this->customer->id));

        $service = app(CustomerReceiptService::class);
        $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-12-15',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '7117.50']],
        ]));

        $this->assertSame('10000.00', app(CustomerLedgerService::class)->balance((int) $this->customer->id));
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
        $this->assertSame(0, SalesInvoice::query()->count());
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }
}
