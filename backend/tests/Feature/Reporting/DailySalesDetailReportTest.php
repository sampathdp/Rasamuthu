<?php

namespace Tests\Feature\Reporting;

use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class DailySalesDetailReportTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const URL = '/api/v1/reports/daily-detail?date=2026-12-05';

    private const EVERYTHING = ['reports.sales.view', 'sales.invoices.view', 'sales.invoices.view_all', 'collections.receipts.view', 'collections.receipts.view_all', 'expenses.view', 'expenses.view_all'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->cashAccountId();
    }

    /**
     * A posted invoice of 10 units at 100.00.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function postedInvoice(string $saleType, string $date = '2026-12-05', string $discountPercent = '0', array $overrides = []): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '60.00');

        return app(SalesInvoiceService::class)->post($this->draftInvoice(
            $customer, $warehouse, [['product' => $product, 'quantity' => '10', 'discount_percent' => $discountPercent]], $saleType, ['invoice_date' => $date] + $overrides,
        ));
    }

    /**
     * A posted receipt of 2026-12-05.
     *
     * @param  array<string, string>  $tenders  amount by payment method code
     * @param  array<int, string>  $allocations  amount by invoice id
     */
    private function collect(SalesInvoice $invoice, array $tenders, array $allocations): void
    {
        $service = app(CustomerReceiptService::class);
        $receipt = $service->post($service->create([
            'branch_id' => (int) $invoice->branch_id,
            'customer_id' => (int) $invoice->customer_id,
            'receipt_date' => '2026-12-05',
            'payments' => array_map(fn (string $code, string $amount): array => [
                'payment_method_id' => $this->paymentMethodId($code),
                'cash_bank_account_id' => $code === 'CASH' ? $this->cashAccountId() : $this->bankAccountId(),
                'amount' => $amount,
                'reference' => 'REF-1',
            ], array_keys($tenders), $tenders),
        ]));
        if ($allocations !== []) {
            $service->allocate($receipt, $allocations);
        }
    }

    public function test_it_reports_sales_discounts_and_returns_of_the_day(): void
    {
        $this->postedInvoice('cash');
        $credit = $this->postedInvoice('credit', discountPercent: '10');
        $this->postedInvoice('credit', '2026-12-04');
        app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $credit->id,
            'return_date' => '2026-12-05',
            'items' => [['line_number' => 1, 'quantity' => '4', 'stock_condition' => 'sellable']],
        ]);
        $this->actingWithPermissions(self::EVERYTHING);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.sales.invoice_count', 2)
            ->assertJsonPath('data.sales.gross_sales', '2000.00')
            ->assertJsonPath('data.sales.discounts', '100.00')
            ->assertJsonPath('data.sales.total_sales', '1900.00')
            ->assertJsonPath('data.sales.cash_sales', '1000.00')
            ->assertJsonPath('data.sales.credit_sales', '900.00')
            ->assertJsonPath('data.sales.returns_total', '360.00')
            ->assertJsonPath('data.sales.sales_after_returns', '1540.00')
            ->assertJsonMissingPath('data.sales.cost')
            ->assertJsonCount(2, 'data.invoices')
            ->assertJsonPath('data.invoices.0.collected_today', '1000.00')
            ->assertJsonPath('data.invoices.1.discount', '100.00')
            ->assertJsonPath('data.invoices.1.balance_due', '540.00')
            ->assertJsonPath('data.returns.0.invoice_number', $credit->invoice_number)
            ->assertJsonPath('data.returns.0.items.0.quantity', '4.0000')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.reversed', [])
            ->assertJsonPath('data.expenses', []);
    }

    public function test_it_splits_collections_into_todays_invoices_old_invoices_and_advances(): void
    {
        $this->postedInvoice('cash');
        $today = $this->postedInvoice('credit');
        $old = $this->postedInvoice('credit', '2026-12-04');
        $this->collect($today, ['CASH' => '200.00'], [(int) $today->id => '200.00']);
        $this->collect($old, ['CASH' => '300.00'], [(int) $old->id => '250.00']);
        $this->collect($old, ['BANK_TRANSFER' => '400.00', 'CASH' => '100.00'], [(int) $old->id => '500.00']);
        $this->actingWithPermissions(self::EVERYTHING);

        $response = $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.collections.receipt_count', 4)
            ->assertJsonPath('data.collections.total', '2000.00')
            ->assertJsonPath('data.collections.today', '1200.00')
            ->assertJsonPath('data.collections.old', '750.00')
            ->assertJsonPath('data.collections.opening', '0.00')
            ->assertJsonPath('data.collections.advance', '50.00')
            ->assertJsonPath('data.receipts.2.old', '250.00')
            ->assertJsonPath('data.receipts.2.against.0.invoice_number', $old->invoice_number)
            ->assertJsonPath('data.receipts.2.against.0.invoice_date', '2026-12-04')
            ->assertJsonCount(2, 'data.receipts.3.methods');

        // The payment methods and the representatives add up to the same collections.
        foreach (['data.collections.by_method' => 'total', 'data.representatives' => 'collected'] as $path => $column) {
            $this->assertSame('2000.00', (string) Decimal::money(Decimal::sum(array_column($response->json($path), $column))));
        }
    }

    public function test_an_opening_balance_payment_is_shown_on_its_own(): void
    {
        $customer = $this->customer();
        app(CustomerOpeningBalanceService::class)->post($customer, '1000', '2026-12-01');
        $service = app(CustomerReceiptService::class);
        $receipt = $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-05',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '400.00']],
        ]));
        $service->allocateToOpeningBalance($receipt, '400');
        $this->actingWithPermissions(self::EVERYTHING);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.collections.opening', '400.00')
            ->assertJsonPath('data.collections.old', '0.00')
            ->assertJsonPath('data.collections.advance', '0.00');
    }

    public function test_a_reversed_receipt_is_listed_but_not_collected(): void
    {
        $invoice = $this->postedInvoice('credit');
        $service = app(CustomerReceiptService::class);
        $receipt = $service->post($service->create([
            'branch_id' => (int) $invoice->branch_id,
            'customer_id' => (int) $invoice->customer_id,
            'receipt_date' => '2026-12-05',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '400.00']],
        ]));
        $service->reverse($receipt, 'Wrong customer');
        $this->actingWithPermissions(self::EVERYTHING);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.collections.total', '0.00')
            ->assertJsonPath('data.receipts', [])
            ->assertJsonPath('data.reversed.0.kind', 'receipt')
            ->assertJsonPath('data.reversed.0.reason', 'Wrong customer');
    }

    public function test_it_filters_by_representative_with_a_public_id(): void
    {
        $representative = $this->representative();
        $this->postedInvoice('credit', overrides: ['sales_representative_id' => $representative->id]);
        $this->postedInvoice('credit');
        $this->actingWithPermissions(self::EVERYTHING);

        $this->getJson(self::URL.'&sales_representative_id='.$representative->ulid)
            ->assertOk()
            ->assertJsonPath('data.sales.total_sales', '1000.00')
            ->assertJsonCount(1, 'data.representatives')
            ->assertJsonPath('data.representatives.0.name', $representative->name);
    }

    public function test_it_leaves_out_what_the_user_may_not_see(): void
    {
        $this->postedInvoice('cash');
        Sanctum::actingAs($this->userWithPermissions(['reports.sales.view']));

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.sales.total_sales', '0.00')
            ->assertJsonPath('data.collections', null)
            ->assertJsonPath('data.receipts', null)
            ->assertJsonPath('data.invoices', null)
            ->assertJsonPath('data.expenses', null);

        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.view']));
        $this->getJson(self::URL)->assertForbidden();
    }
}
