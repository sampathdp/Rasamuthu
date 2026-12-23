<?php

namespace Tests\Feature\Reporting;

use App\Modules\AccessControl\Support\PermissionRegistry;
use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class DailySummaryReportTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const URL = '/api/v1/reports/daily-summary?date=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->cashAccountId();
    }

    /**
     * A posted invoice of 10 units at 100.00.
     */
    private function postedInvoice(string $saleType, string $date = '2026-12-05'): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '60.00');

        return app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']], $saleType, ['invoice_date' => $date]));
    }

    public function test_it_totals_the_sales_collections_credit_and_returns_of_the_day(): void
    {
        $this->postedInvoice('cash');
        $invoice = $this->postedInvoice('credit');
        $date = $invoice->invoice_date->toDateString();
        app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => $date,
            'items' => [['line_number' => 1, 'quantity' => '4', 'stock_condition' => 'sellable']],
        ]);
        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view_all', 'collections.receipts.view_all']);

        $this->getJson(self::URL.$date)
            ->assertOk()
            ->assertJsonPath('data.invoice_count', 2)
            ->assertJsonPath('data.total_sales', '2000.00')
            ->assertJsonPath('data.cash_sales', '1000.00')
            ->assertJsonPath('data.credit_sales', '1000.00')
            ->assertJsonPath('data.returns_total', '400.00')
            ->assertJsonPath('data.total_collections', '1000.00')
            ->assertJsonPath('data.credit_collections', '0.00')
            ->assertJsonPath('data.collections_by_method.0.total', '1000.00');
    }

    /**
     * A receipt of 2026-12-05 allocated to one invoice, or left as an advance when $allocated is zero.
     *
     * @param  array<string, string>  $tenders  amount by payment method code
     */
    private function collect(SalesInvoice $invoice, array $tenders, string $allocated): void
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
        if ($allocated !== '0.00') {
            $service->allocate($receipt, [(int) $invoice->id => $allocated]);
        }
    }

    public function test_it_splits_the_cash_of_the_day_into_todays_sales_old_bills_and_advances(): void
    {
        $this->postedInvoice('cash');
        $today = $this->postedInvoice('credit');
        $old = $this->postedInvoice('credit', '2026-12-04');
        $this->collect($today, ['CASH' => '200.00'], '200.00');
        $this->collect($old, ['CASH' => '300.00'], '250.00');
        // Only the cash part of a mixed receipt counts.
        $this->collect($old, ['CASH' => '100.00', 'BANK_TRANSFER' => '400.00'], '500.00');
        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view_all', 'collections.receipts.view_all']);

        $this->getJson(self::URL.'2026-12-05')
            ->assertOk()
            ->assertJsonPath('data.total_collections', '2000.00')
            ->assertJsonPath('data.cash_collections', [
                'total' => '1600.00',
                'today_sales' => '1200.00',
                'old_bills' => '350.00',
                'advance' => '50.00',
            ])
            ->assertJsonCount(3, 'data.cash_by_customer')
            // Largest first; two receipts of one customer make one line.
            ->assertJsonPath('data.cash_by_customer.0.total', '1000.00')
            ->assertJsonPath('data.cash_by_customer.1.customer.name', $old->customer->name)
            ->assertJsonPath('data.cash_by_customer.1.customer.id', $old->customer->ulid)
            ->assertJsonPath('data.cash_by_customer.1.total', '400.00')
            ->assertJsonPath('data.cash_by_customer.1.old_bills', '350.00')
            ->assertJsonPath('data.cash_by_customer.1.advance', '50.00')
            ->assertJsonPath('data.cash_by_customer.2.today_sales', '200.00');

        $this->getJson(self::URL.'2026-12-04')
            ->assertOk()
            ->assertJsonPath('data.cash_collections.total', '0.00')
            ->assertJsonPath('data.cash_by_customer', []);
    }

    public function test_cash_paid_to_an_opening_balance_counts_as_old_bills(): void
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
        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view_all', 'collections.receipts.view_all']);

        $this->getJson(self::URL.'2026-12-05')
            ->assertOk()
            ->assertJsonPath('data.cash_collections', ['total' => '400.00', 'today_sales' => '0.00', 'old_bills' => '400.00', 'advance' => '0.00']);
    }

    public function test_a_user_without_view_all_or_a_representative_sees_nothing(): void
    {
        $date = $this->postedInvoice('cash')->invoice_date->toDateString();
        Sanctum::actingAs($this->userWithPermissions(['reports.sales.view']));

        $this->getJson(self::URL.$date)
            ->assertOk()
            ->assertJsonPath('data.total_sales', '0.00')
            ->assertJsonPath('data.total_collections', '0.00');
    }

    public function test_the_sales_representative_role_may_open_it(): void
    {
        Sanctum::actingAs($this->representativeUser(PermissionRegistry::defaultRoles()['sales_representative']['permissions']));

        $this->getJson(self::URL.'2026-12-05')->assertOk();
    }
}
