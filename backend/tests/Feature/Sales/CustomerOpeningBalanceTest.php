<?php

namespace Tests\Feature\Sales;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Reporting\Reports\ReceivablesAgingReport;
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

    public function test_receipts_pay_the_opening_balance_down_to_zero_without_new_journals(): void
    {
        $openings = app(CustomerOpeningBalanceService::class);
        $openings->post($this->customer, '1000', '2026-12-14');

        $first = $this->receipt('400');
        $journals = \DB::table('journal_entries')->count();
        app(CustomerReceiptService::class)->allocateToOpeningBalance($first, '400');

        $this->assertSame($journals, \DB::table('journal_entries')->count());
        $this->assertSame('600.00', $openings->outstanding((int) $this->customer->id));
        $this->assertSame('400.00', $openings->find((int) $this->customer->id)['paid']);
        $this->assertSame('0.00', $first->fresh()->unallocated_amount);
        $this->assertSame('600.00', $this->ledgerBalance('1200'));

        $row = app(ReceivablesAgingReport::class)->generate('2026-12-31')['rows']->firstWhere('customer_id', $this->customer->ulid);
        $this->assertSame('600.00', $row->opening_balance);
        $this->assertSame('600.00', $row->total_due);

        $second = $this->receipt('700');
        try {
            app(CustomerReceiptService::class)->allocateToOpeningBalance($second, '700');
            $this->fail('Paid more than what was still open.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('OPENING_BALANCE_EXCEEDED', $exception->errorCode);
        }

        app(CustomerReceiptService::class)->autoAllocate($second);
        $this->assertSame('0.00', $openings->outstanding((int) $this->customer->id));
        $this->assertSame('100.00', $second->fresh()->unallocated_amount);
        $this->assertSame('-100.00', $this->ledgerBalance('1200'));

        $row = app(ReceivablesAgingReport::class)->generate('2026-12-31')['rows']->firstWhere('customer_id', $this->customer->ulid);
        $this->assertSame('0.00', $row->opening_balance);

        app(CustomerReceiptService::class)->reverse($first, 'wrong customer');
        $this->assertSame('400.00', $openings->outstanding((int) $this->customer->id));
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_the_opening_balance_can_be_corrected_once_and_not_below_what_was_paid(): void
    {
        $openings = app(CustomerOpeningBalanceService::class);
        $openings->post($this->customer, '1000', '2026-12-14');
        app(CustomerReceiptService::class)->allocateToOpeningBalance($this->receipt('300'), '300');

        try {
            $openings->set($this->customer, '200', '2026-12-15');
            $this->fail('Lowered the balance below what was paid.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('OPENING_BALANCE_BELOW_PAID', $exception->errorCode);
        }

        $openings->set($this->customer, '900', '2026-12-15');
        $this->assertSame('600.00', $openings->outstanding((int) $this->customer->id));
        $this->assertFalse($openings->find((int) $this->customer->id)['editable']);

        try {
            $openings->set($this->customer, '800', '2026-12-16');
            $this->fail('A second correction was accepted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('OPENING_BALANCE_ALREADY_CORRECTED', $exception->errorCode);
        }
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_the_opening_balance_can_be_moved_to_an_earlier_date(): void
    {
        $openings = app(CustomerOpeningBalanceService::class);
        $openings->post($this->customer, '1000', '2026-12-14');
        app(CustomerReceiptService::class)->allocateToOpeningBalance($this->receipt('300'), '300');

        $openings->set($this->customer, '1000', '2026-08-05');

        $current = $openings->find((int) $this->customer->id);
        $this->assertSame('2026-08-05', $current['date']);
        $this->assertSame('1000.00', $current['amount']);
        $this->assertSame('700.00', $current['outstanding']);
        $this->assertFalse($current['editable']);
        $ledger = app(CustomerLedgerService::class);
        $this->assertSame('0.00', $ledger->balance((int) $this->customer->id, '2026-08-04'));
        $this->assertSame('1000.00', $ledger->balance((int) $this->customer->id, '2026-08-05'));
        $this->assertSame('1000.00', $ledger->balance((int) $this->customer->id, '2026-12-14'));
        $this->assertSame('700.00', $ledger->balance((int) $this->customer->id));
        $this->assertSame('700.00', $this->ledgerBalance('1200'));
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_a_correction_without_a_date_keeps_the_opening_date(): void
    {
        $openings = app(CustomerOpeningBalanceService::class);
        $openings->set($this->customer, '-1000', '2026-08-05');
        $openings->set($this->customer, '-900');

        $current = $openings->find((int) $this->customer->id);
        $this->assertSame('2026-08-05', $current['date']);
        $this->assertSame('-900.00', $current['amount']);
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    private function receipt(string $amount): CustomerReceipt
    {
        $service = app(CustomerReceiptService::class);

        return $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-12-15',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => $amount]],
        ]));
    }
}
