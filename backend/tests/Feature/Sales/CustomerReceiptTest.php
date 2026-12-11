<?php

namespace Tests\Feature\Sales;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class CustomerReceiptTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Customer $customer;

    /** @var list<SalesInvoice> */
    private array $invoices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();

        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '100', '60');
        $this->customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '50000.00', 'credit_days' => 30]);

        foreach (['2026-12-01' => '3', '2026-12-03' => '5'] as $date => $quantity) {
            $this->invoices[] = app(SalesInvoiceService::class)->post(
                $this->draftInvoice($this->customer, $warehouse, [['product' => $product, 'quantity' => $quantity]], 'credit', ['invoice_date' => $date])
            );
        }
    }

    private function receipt(string $amount): CustomerReceipt
    {
        $service = app(CustomerReceiptService::class);

        return $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => $amount]],
        ]));
    }

    public function test_receipt_posts_cash_against_receivables_and_auto_allocates_oldest_first(): void
    {
        $receipt = app(CustomerReceiptService::class)->autoAllocate($this->receipt('450.00'));

        $this->assertSame('450.00', (string) $receipt->allocated_amount);
        $this->assertSame('0.00', (string) $receipt->unallocated_amount);

        [$older, $newer] = array_map(fn (SalesInvoice $i) => $i->fresh(), $this->invoices);
        $this->assertSame(PaymentStatus::Paid, $older->payment_status);
        $this->assertSame('0.00', (string) $older->balance_due);
        $this->assertSame(PaymentStatus::Partial, $newer->payment_status);
        $this->assertSame('350.00', (string) $newer->balance_due);

        $this->assertSame('450.00', $this->ledgerBalance('1010'));
        $this->assertSame('350.00', $this->ledgerBalance('1200'));
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_over_allocation_is_rejected(): void
    {
        $service = app(CustomerReceiptService::class);
        $receipt = $this->receipt('1000.00');

        foreach ([
            [[$this->invoices[0]->id => '301.00'], 'ALLOCATION_EXCEEDS_BALANCE'],
            [[$this->invoices[0]->id => '300.00', $this->invoices[1]->id => '500.00'], null],
            [[$this->invoices[1]->id => '0.01'], 'ALLOCATION_EXCEEDS_BALANCE'],
        ] as [$plan, $expected]) {
            try {
                $receipt = $service->allocate($receipt->fresh(), $plan);
                $this->assertNull($expected, "Expected {$expected}.");
            } catch (BusinessRuleException $exception) {
                $this->assertSame($expected, $exception->errorCode);
            }
        }

        $this->assertSame('200.00', (string) $receipt->fresh()->unallocated_amount);
    }

    public function test_reversing_a_receipt_restores_invoice_balances(): void
    {
        $service = app(CustomerReceiptService::class);
        $receipt = $service->autoAllocate($this->receipt('800.00'));

        $service->reverse($receipt, 'Cheque returned');

        foreach ($this->invoices as $invoice) {
            $this->assertSame((string) $invoice->grand_total, (string) $invoice->fresh()->balance_due);
            $this->assertSame(PaymentStatus::Unpaid, $invoice->fresh()->payment_status);
        }
        $this->assertSame('0.00', $this->ledgerBalance('1010'));
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }
}
