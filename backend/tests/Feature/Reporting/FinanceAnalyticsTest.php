<?php

namespace Tests\Feature\Reporting;

use App\Modules\Accounting\Reports\ProfitAndLossReport;
use App\Modules\Accounting\Reports\TrialBalanceReport;
use App\Modules\Banking\Models\Cheque;
use App\Modules\Banking\Services\ChequeService;
use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Products\Models\Product;
use App\Modules\Reporting\Engine\ReportCatalogue;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * One customer with two credit invoices and five receipts: cash, an uncleared cheque, a returned
 * cheque, a reversed receipt and an unallocated one.
 *
 * Sales 1500.00; posted collections 750.00 (of which 400.00 uncleared); outstanding 750.00.
 */
class FinanceAnalyticsTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const PERIOD = 'date_from=2026-11-01&date_to=2026-12-31';

    private Customer $customer;

    private Product $product;

    private SalesInvoice $first;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00:00');
        $this->setUpErp();

        $this->customer = $this->customer(['name' => 'Perera Stores', 'is_credit_allowed' => true, 'credit_limit' => '10000.00', 'credit_days' => 30]);
        $this->product = $this->product('100.0000', ['reorder_level' => '200']);
        $warehouse = $this->warehouse();
        $this->receiveStock($this->product, $warehouse, '100', '60.00', '2026-11-01');

        $invoices = app(SalesInvoiceService::class);
        $this->first = $invoices->post($this->draftInvoice($this->customer, $warehouse, [['product' => $this->product, 'quantity' => '10']], 'credit', ['invoice_date' => '2026-11-01']));
        $invoices->post($this->draftInvoice($this->customer, $warehouse, [['product' => $this->product, 'quantity' => '5']], 'credit', ['invoice_date' => '2026-12-05']));

        $this->receipt('CASH', '300.00', '2026-12-06');
        $this->receipt('CHEQUE', '400.00', '2026-12-07', '000001');
        $bounced = $this->receipt('CHEQUE', '200.00', '2026-12-07', '000002');
        $cheques = app(ChequeService::class);
        $cheque = Cheque::query()->findOrFail($bounced->payments()->value('cheque_id'));
        $cheques->deposit([$cheque->id], $this->bankAccountId(), '2026-12-08', null);
        $cheques->returnCheque($cheque->refresh(), '2026-12-09', 'Insufficient funds');
        app(CustomerReceiptService::class)->reverse($this->receipt('CASH', '100.00', '2026-12-10'), 'Entered twice');
        $this->receipt('CASH', '50.00', '2026-12-11', allocate: false);
    }

    private function receipt(string $method, string $amount, string $date, ?string $reference = null, bool $allocate = true): CustomerReceipt
    {
        $service = app(CustomerReceiptService::class);
        $receipt = $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => $date,
            'payments' => [['payment_method_id' => $this->paymentMethodId($method), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => $amount, 'reference' => $reference]],
        ]));

        return $allocate ? $service->autoAllocate($receipt) : $receipt;
    }

    private function actAsAccountant(): void
    {
        $this->actingWithPermissions([
            'reports.sales.view', 'reports.receivables.view', 'reports.inventory.view', 'accounting.reports.view',
            'accounting.cheques.view', 'tax.view', 'expenses.view', 'expenses.view_all', 'gps.view', 'inventory.view_all',
            'inventory.costs.view', 'sales.invoices.view', 'sales.invoices.view_all', 'collections.receipts.view',
            'collections.receipts.view_all', 'master_data.customers.view', 'master_data.customers.view_all',
        ]);
    }

    /** @return array<string, mixed> */
    private function report(string $key, string $query = ''): array
    {
        $response = $this->getJson("/api/v1/reports/run/{$key}?".self::PERIOD.$query);
        $this->assertSame(200, $response->status(), "{$key}: {$response->getContent()}");

        return $response->json('data');
    }

    public function test_every_report_of_the_catalogue_runs_and_exports(): void
    {
        $this->actAsAccountant();
        $keys = array_map(fn ($report): string => $report->key(), app(ReportCatalogue::class)->all());
        $this->getJson('/api/v1/reports/catalog')->assertOk()->assertJsonCount(count($keys), 'data.reports');

        foreach ($keys as $key) {
            $extra = $key === 'general-ledger' ? '&account_code=1200' : '';
            $this->report($key, $extra);
            $this->assertStringContainsString('Report', $this->get("/api/v1/reports/export/{$key}?format=csv&".self::PERIOD.$extra)->assertOk()->streamedContent(), $key);
            $this->get("/api/v1/reports/export/{$key}?format=xlsx&".self::PERIOD.$extra)->assertOk()->assertDownload();
        }
    }

    public function test_every_sortable_column_and_search_work(): void
    {
        // Far more requests than a person sends in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->actAsAccountant();

        foreach (app(ReportCatalogue::class)->all() as $report) {
            $extra = $report->key() === 'general-ledger' ? '&account_code=1200' : '';
            foreach ($this->report($report->key(), $extra)['columns'] as $column) {
                if ($column['sortable']) {
                    $this->report($report->key(), "{$extra}&sort=-{$column['key']}&search=a");
                }
            }
        }
    }

    public function test_collections_count_neither_returned_cheques_nor_reversed_receipts(): void
    {
        $this->actAsAccountant();

        $totals = $this->report('collection-summary', '&group_by=method')['totals'];
        $this->assertSame('750.00', $totals['collected']);
        $this->assertSame('350.00', $totals['cash']);
        $this->assertSame('400.00', $totals['cheque']);
        $this->assertSame('400.00', $totals['pending_cheques']);
        $this->assertSame('200.00', $totals['returned_cheques']);
        $this->assertSame('100.00', $totals['reversed']);
        $this->assertSame(3, $totals['receipt_count']);

        foreach (['daily-collections', 'collections-by-representative', 'collections-by-customer', 'payment-methods'] as $key) {
            $this->assertSame('750.00', $this->report($key)['totals']['collected'], $key);
        }
        $this->assertSame(5, $this->getJson('/api/v1/reports/run/receipt-register?'.self::PERIOD)->json('meta.total'));
        $this->assertSame('100.00', $this->report('receipt-reversals')['totals']['reversal_amount']);
        $this->assertSame('50.00', $this->report('unallocated-receipts')['totals']['unallocated']);
        $this->assertSame('600.00', $this->report('cheques')['totals']['amount']);
        $this->assertCount(1, $this->report('cheques', '&cheque_status=returned')['rows']);
    }

    public function test_receivables_agree_with_the_control_account_and_age_by_due_date(): void
    {
        $this->actAsAccountant();

        $outstanding = $this->report('customer-outstanding');
        $this->assertSame('750.00', $outstanding['totals']['outstanding']);
        $this->assertSame(number_format((float) $this->ledgerBalance('1200'), 2, '.', ''), $outstanding['totals']['outstanding']);
        $this->assertSame('300.00', $outstanding['totals']['overdue']);
        $this->assertSame('9250.00', $outstanding['totals']['available_credit']);

        // Open invoices are 800.00: the unallocated 50.00 is deducted only from the balance.
        $ageing = $this->report('receivables-ageing');
        $this->assertSame('800.00', $ageing['totals']['outstanding']);
        $summary = array_column($ageing['summary'], 'value', 'label');
        $this->assertSame('300.00', $summary['1-30 days']);
        $this->assertSame('500.00', $summary['Not due']);
        $this->assertSame('-50.00', $summary['Owed outside open invoices']);

        $overdue = $this->report('invoice-collection-status', '&collection_status=overdue');
        $this->assertSame([$this->first->invoice_number], array_column($overdue['rows'], 'invoice_number'));
        $this->assertSame('7.50', $this->report('credit-utilization')['rows'][0]['utilization']);
    }

    public function test_the_ageing_names_unallocated_receipts_by_customer_so_clients_can_deduct_them(): void
    {
        $this->actAsAccountant();

        $data = $this->getJson('/api/v1/reports/receivables-aging?as_of=2026-12-20')->assertOk()->json('data');

        $this->assertSame([$this->customer->ulid => '50.00'], $data['unallocated_receipts_by_customer_id']);
        $this->assertSame($this->customer->ulid, $data['rows'][0]['customer_id']);
        $this->assertSame('800.00', $data['rows'][0]['total_due']);
    }

    public function test_stock_reports_and_the_cost_permission(): void
    {
        $this->actAsAccountant();

        $this->assertSame('85.0000', $this->report('stock-overview')['rows'][0]['total_quantity']);
        $this->assertSame('5100.00', $this->report('stock-valuation')['totals']['value']);
        $this->assertSame('115.0000', $this->report('low-stock')['rows'][0]['shortfall']);
        $movements = $this->report('stock-movements');
        // Newest first: the two sales, then the opening stock.
        $this->assertSame(['5.0000', '10.0000', '0.0000'], array_column($movements['rows'], 'quantity_out'));
        $this->assertSame('85.0000', $movements['rows'][0]['balance']);

        $this->actingWithPermissions(['reports.inventory.view', 'inventory.view_all']);
        $this->getJson('/api/v1/reports/run/stock-valuation')->assertForbidden();
        $this->getJson('/api/v1/reports/run/stock-overview')->assertOk();
        // Without "view all" and with no warehouse of their own, nothing is shown.
        $this->actingWithPermissions(['reports.inventory.view']);
        $this->getJson('/api/v1/reports/run/stock-overview')->assertOk()->assertJsonCount(0, 'data.rows');
    }

    public function test_stock_batch_and_ageing_reports_show_the_fifo_layers(): void
    {
        $this->actAsAccountant();

        $batches = $this->report('stock-batches');
        $this->assertSame('85.0000', $batches['rows'][0]['quantity']);
        $this->assertSame(49, $batches['rows'][0]['age_days']);
        $this->assertSame('5100.00', $batches['totals']['value']);

        $ageing = $this->report('stock-ageing')['rows'][0];
        $this->assertSame('0.0000', $ageing['age_0_30']);
        $this->assertSame('85.0000', $ageing['age_31_60']);
        $this->assertSame('5100.00', $ageing['value']);

        foreach (['stock-batches', 'stock-ageing'] as $key) {
            $this->get("/api/v1/reports/export/{$key}?format=xlsx")->assertOk();
            $this->get("/api/v1/reports/export/{$key}?format=csv")->assertOk();
        }

        // Without the cost permission the quantities are shown and the costs are not.
        $this->actingWithPermissions(['reports.inventory.view', 'inventory.view_all']);
        $this->assertArrayNotHasKey('unit_cost', $this->report('stock-batches')['rows'][0]);
        $this->assertArrayNotHasKey('value', $this->report('stock-ageing')['rows'][0]);
    }

    public function test_financial_reports_match_the_accounting_engine(): void
    {
        $this->actAsAccountant();

        $statement = app(ProfitAndLossReport::class)->generate('2026-11-01', '2026-12-31', null);
        $cards = array_column($this->report('profit-and-loss')['summary'], 'value', 'label');
        $this->assertSame($statement['net_profit'], $cards['Net profit']);
        $this->assertSame('1500.00', $cards['Revenue']);
        $this->assertSame('900.00', $cards['Cost of sales']);

        $balance = app(TrialBalanceReport::class)->generate('2026-12-31', '2026-11-01', null);
        $this->assertSame($balance['totals']['closing_debit'], $this->report('trial-balance')['totals']['closing_debit']);

        $ledger = $this->report('general-ledger', '&account_code=1200');
        $this->assertSame('750.00', array_column($ledger['summary'], 'value', 'label')['Closing balance']);
        $this->assertSame([], $this->report('general-ledger')['rows']);

        $this->assertSame('Yes', array_column($this->report('balance-sheet')['summary'], 'value', 'label')['Balanced']);
    }

    public function test_expense_and_tax_reports_total_posted_records(): void
    {
        $expenses = app(ExpenseService::class);
        $expense = $expenses->submit([
            'branch_id' => $this->branch->id,
            'expense_category_id' => DB::table('expense_categories')->where('code', 'FUEL')->value('id'),
            'expense_date' => '2026-12-05',
            'net_amount' => '1500.00',
            'paid_from_account_id' => $this->cashAccountId(),
        ]);
        $this->actAsAccountant();
        $this->assertSame([], $this->report('expenses')['rows']);
        $expenses->post($expense->status->value === 'submitted' ? $expenses->approve($expense) : $expense);
        $this->assertSame('1500.00', $this->report('expenses')['totals']['total_amount']);

        foreach ([['18.00', '100.00'], ['-18.00', '-100.00']] as $index => [$tax, $taxable]) {
            DB::table('tax_transactions')->insert([
                'tax_type_id' => DB::table('tax_types')->value('id'), 'direction' => 'output', 'transaction_date' => '2026-12-05',
                'source_type' => 'test', 'source_id' => $index + 1, 'source_reference' => 'TEST',
                'taxable_amount' => $taxable, 'tax_amount' => $tax, 'journal_entry_id' => DB::table('journal_entries')->value('id'),
            ]);
        }
        $this->assertSame('0.00', $this->report('tax-summary')['rows'][0]['tax_amount']);
    }

    public function test_route_activity_counts_gps_points_by_business_day(): void
    {
        $representative = $this->representative();
        $device = DB::table('mobile_devices')->insertGetId([
            'ulid' => (string) Str::ulid(), 'device_identifier' => 'dev-report', 'platform' => 'android',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // 20:00 UTC on 4 December is 01:30 on 5 December in Sri Lanka.
        foreach (['2026-12-04 20:00:00', '2026-12-05 04:00:00'] as $at) {
            DB::table('gps_locations')->insert([
                'mobile_device_id' => $device, 'sales_representative_id' => $representative->id, 'client_point_id' => (string) Str::ulid(),
                'latitude' => 6.7, 'longitude' => 81.1, 'event_type' => 'track', 'recorded_at' => $at, 'received_at' => $at,
            ]);
        }
        $this->actAsAccountant();

        $rows = $this->report('route-activity')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(['2026-12-05', 2, '01:30', '09:30'], [$rows[0]['activity_date'], $rows[0]['points'], $rows[0]['first_point'], $rows[0]['last_point']]);
    }

    public function test_the_dashboard_agrees_with_the_reports(): void
    {
        $this->actAsAccountant();

        $data = $this->getJson('/api/v1/reports/dashboard?'.self::PERIOD)->assertOk()->json('data');
        $cards = array_column($data['cards'], 'value', 'label');
        $this->assertSame('1500.00', $cards['Net sales']);
        $this->assertSame(2, $cards['Invoices']);
        $this->assertSame('750.00', $cards['Posted collections']);
        $this->assertSame('750.00', $cards['Outstanding']);
        $this->assertSame('300.00', $cards['Overdue']);

        $charts = array_column($data['charts'], null, 'key');
        $this->assertSame(['2026-11', '2026-12'], $charts['trend-month']['labels']);
        $this->assertSame(['0.00', '750.00'], $charts['trend-month']['series'][1]['data']);
        $this->assertSame(['Perera Stores'], $charts['top-customers']['labels']);
        $this->assertArrayHasKey('trend-day', $charts);
        $this->assertArrayHasKey('ageing', $charts);

        $options = $this->getJson('/api/v1/reports/filter-options')->assertOk()->json('data');
        $this->assertNotEmpty($options['references']['branch_id']);
        $this->assertNotEmpty($options['references']['payment_method_id']);
        $this->assertNotEmpty($options['financial_years']);

        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/reports/dashboard')->assertOk()->assertJsonCount(0, 'data.cards')->assertJsonCount(0, 'data.charts');
        $this->getJson('/api/v1/reports/filter-options')->assertOk()->assertJsonCount(0, 'data.references');
    }

    public function test_a_representative_sees_nothing_of_others_on_any_report_or_the_dashboard(): void
    {
        $user = $this->representativeUser([
            'reports.sales.view', 'reports.receivables.view', 'sales.invoices.view', 'collections.receipts.view', 'accounting.cheques.view',
        ]);
        Sanctum::actingAs($user);

        foreach (app(ReportCatalogue::class)->permitted($user) as $report) {
            $this->assertSame([], $this->report($report->key())['rows'], $report->key());
        }
        $cards = array_column($this->getJson('/api/v1/reports/dashboard?'.self::PERIOD)->json('data.cards'), 'value', 'label');
        $this->assertSame(['0.00', '0.00', '0.00'], [$cards['Net sales'], $cards['Posted collections'], $cards['Outstanding']]);
    }
}
