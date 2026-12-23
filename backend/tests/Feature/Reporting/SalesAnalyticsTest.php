<?php

namespace Tests\Feature\Reporting;

use App\Modules\Customers\Models\Customer;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SalesAnalyticsTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const PERIOD = 'date_from=2026-12-01&date_to=2026-12-31';

    private const KEYS = [
        'sales-summary', 'daily-sales', 'monthly-sales', 'sales-by-representative', 'sales-by-customer',
        'sales-by-product', 'sales-by-category', 'sales-by-route', 'invoice-register', 'sales-returns', 'returned-items',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * A posted credit invoice of 10 units at 100.00, costing 60.00 each.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function postedInvoice(array $overrides = [], ?Customer $customer = null): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer ??= $this->customer();
        $customer->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30])->save();
        $this->receiveStock($product, $warehouse, '100', '60.00');

        return app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']], 'credit', $overrides));
    }

    private function returnFour(SalesInvoice $invoice): void
    {
        app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '4', 'stock_condition' => 'sellable']],
        ]);
    }

    private function actAsManager(): void
    {
        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view', 'sales.invoices.view_all']);
    }

    public function test_every_sales_report_runs_and_exports(): void
    {
        $this->returnFour($this->postedInvoice());
        $this->actAsManager();

        foreach (self::KEYS as $key) {
            $response = $this->getJson("/api/v1/reports/run/{$key}?".self::PERIOD);
            $this->assertSame(200, $response->status(), "{$key}: {$response->getContent()}");
            $this->assertNotEmpty($response->json('data.rows'), $key);

            $csv = $this->get("/api/v1/reports/export/{$key}?format=csv&".self::PERIOD);
            $csv->assertOk();
            $this->assertStringContainsString('2026-12-01 to 2026-12-31', $csv->streamedContent(), $key);

            $this->get("/api/v1/reports/export/{$key}?format=xlsx&".self::PERIOD)->assertOk()->assertDownload();
        }
    }

    public function test_sales_figures_deduct_returns_once_and_agree_between_reports(): void
    {
        $this->returnFour($this->postedInvoice());
        $this->actAsManager();

        $summary = $this->getJson('/api/v1/reports/run/sales-summary?group_by=customer&'.self::PERIOD)->assertOk();
        $summary->assertJsonPath('data.totals.invoice_count', 1)
            ->assertJsonPath('data.totals.gross_sales', '1000.00')
            ->assertJsonPath('data.totals.returns_total', '400.00')
            ->assertJsonPath('data.totals.net_sales', '600.00')
            ->assertJsonPath('data.totals.credit_sales', '600.00');

        foreach (['sales-by-representative', 'sales-by-customer', 'sales-by-product', 'sales-by-category', 'sales-by-route', 'daily-sales', 'monthly-sales'] as $key) {
            $this->getJson("/api/v1/reports/run/{$key}?".self::PERIOD)->assertJsonPath('data.totals.net_sales', '600.00');
        }

        $this->getJson('/api/v1/reports/run/sales-by-product?'.self::PERIOD)
            ->assertJsonPath('data.rows.0.sold_quantity', '10.0000')
            ->assertJsonPath('data.rows.0.returned_quantity', '4.0000');
    }

    public function test_returned_items_report_shows_each_line_by_condition_and_filters_on_it(): void
    {
        $invoice = $this->postedInvoice();
        $this->warehouse(['name' => 'Returns store', 'warehouse_type' => 'damaged', 'is_sellable_stock' => false]);
        foreach ([['2026-12-10', '3', 'expired'], ['2026-12-11', '2', 'sellable']] as [$date, $quantity, $condition]) {
            app(SalesReturnService::class)->createAndPost([
                'invoice_id' => $invoice->id,
                'return_date' => $date,
                'items' => [['line_number' => 1, 'quantity' => $quantity, 'stock_condition' => $condition]],
            ]);
        }
        $this->actAsManager();

        $all = $this->getJson('/api/v1/reports/run/returned-items?'.self::PERIOD)->assertOk()->assertJsonPath('meta.total', 2);
        $summary = array_column($all->json('data.summary'), 'value', 'label');
        $this->assertSame('300.00', $summary['Expired']);
        $this->assertSame('200.00', $summary['Resaleable']);
        $this->assertSame('0.00', $summary['Damaged']);

        $this->getJson('/api/v1/reports/run/returned-items?return_condition=expired&'.self::PERIOD)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.rows.0.condition_label', 'Expired')
            ->assertJsonPath('data.rows.0.stock_effect', 'Returns & Damages')
            ->assertJsonPath('data.rows.0.warehouse', 'Returns store')
            ->assertJsonPath('data.rows.0.quantity', '3.0000');

        $this->getJson('/api/v1/reports/run/returned-items?return_condition=sellable&'.self::PERIOD)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.rows.0.stock_effect', 'Restocked');

        $this->getJson('/api/v1/reports/run/returned-items?return_condition=bogus&'.self::PERIOD)->assertUnprocessable();
    }

    public function test_reversed_invoices_leave_sales_and_appear_as_reversals(): void
    {
        $invoice = $this->postedInvoice();
        $this->postedInvoice();
        app(SalesInvoiceService::class)->reverse($invoice, 'Wrong customer');
        $this->actAsManager();

        $this->getJson('/api/v1/reports/run/sales-summary?'.self::PERIOD)
            ->assertJsonPath('data.totals.invoice_count', 1)
            ->assertJsonPath('data.totals.net_sales', '1000.00');
        $this->getJson('/api/v1/reports/run/invoice-register?'.self::PERIOD)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.totals.invoice_total', '1000.00');
        $this->getJson('/api/v1/reports/run/sales-returns?date_from=2026-01-01&date_to=2027-12-31')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.rows.0.event', 'Invoice reversal')
            ->assertJsonPath('data.rows.0.reason', 'Wrong customer');
    }

    public function test_cost_and_margin_are_withheld_without_the_cost_permission(): void
    {
        $this->postedInvoice();
        $this->actAsManager();
        $this->getJson('/api/v1/reports/run/sales-summary?'.self::PERIOD)->assertJsonMissingPath('data.totals.cost');

        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view_all', 'inventory.costs.view']);
        $this->getJson('/api/v1/reports/run/sales-summary?'.self::PERIOD)
            ->assertJsonPath('data.totals.cost', '600.00')
            ->assertJsonPath('data.totals.gross_margin', '400.00');
    }

    public function test_a_representative_sees_only_their_own_sales_on_every_report(): void
    {
        $other = $this->representative();
        $otherCustomer = $this->customer(['name' => 'Hidden Stores']);
        $this->returnFour($this->postedInvoice(['sales_representative_id' => $other->id], $otherCustomer));

        $user = $this->representativeUser(['reports.sales.view', 'sales.invoices.view']);
        $this->postedInvoice(['sales_representative_id' => SalesRepresentative::query()->where('user_id', $user->id)->value('id')]);
        Sanctum::actingAs($user);

        foreach (self::KEYS as $key) {
            $query = self::PERIOD."&sales_representative_id={$other->id}&customer_id={$otherCustomer->id}";
            $this->getJson("/api/v1/reports/run/{$key}?{$query}")->assertOk()->assertJsonCount(0, 'data.rows');

            $csv = $this->get("/api/v1/reports/export/{$key}?format=csv&".self::PERIOD)->streamedContent();
            $this->assertStringNotContainsString('Hidden Stores', $csv, $key);
            $this->assertStringNotContainsString($other->name, $csv, $key);
        }
    }

    public function test_filters_sorting_and_pages(): void
    {
        $first = $this->postedInvoice();
        $second = $this->postedInvoice(['invoice_date' => '2026-12-05']);
        $this->actAsManager();
        $url = '/api/v1/reports/run/invoice-register?'.self::PERIOD;

        $this->getJson($url.'&per_page=1&sort=invoice_number')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.rows.0.invoice_number', min($first->invoice_number, $second->invoice_number))
            // Totals cover every page.
            ->assertJsonPath('data.totals.invoice_total', '2000.00');
        $this->getJson($url.'&per_page=1&page=2&sort=invoice_number')->assertJsonPath('data.rows.0.invoice_number', max($first->invoice_number, $second->invoice_number));
        $this->getJson($url.'&customer_id='.$first->customer->ulid)->assertJsonPath('meta.total', 1);
        $this->getJson($url.'&search='.$second->invoice_number)->assertJsonPath('meta.total', 1);
        $this->getJson($url.'&payment_status=paid')->assertJsonPath('meta.total', 0);
        $this->getJson($url.'&sort=password')->assertStatus(422);
        $this->getJson('/api/v1/reports/run/invoice-register?date_from=2026-12-31&date_to=2026-12-01')->assertStatus(422);
    }

    public function test_reports_need_their_permission(): void
    {
        $this->actingWithPermissions(['sales.invoices.view']);
        $this->getJson('/api/v1/reports/run/sales-summary')->assertForbidden();
        $this->get('/api/v1/reports/export/sales-summary?format=csv')->assertForbidden();
        $this->getJson('/api/v1/reports/catalog')->assertOk()->assertJsonCount(0, 'data.reports');
        $this->getJson('/api/v1/reports/run/no-such-report')->assertNotFound();
    }

    public function test_a_branch_locked_user_only_sees_their_branch(): void
    {
        $this->postedInvoice();
        $user = $this->userWithPermissions(['reports.sales.view', 'sales.invoices.view_all']);
        $otherBranch = $this->branch->replicate()->fill(['code' => 'OTHER', 'name' => 'Other branch']);
        $otherBranch->forceFill(['ulid' => strtoupper((string) str()->ulid())])->save();
        $user->forceFill(['default_branch_id' => $otherBranch->id, 'branch_locked' => true])->save();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/reports/run/sales-summary?'.self::PERIOD.'&branch_id='.$this->branch->id)
            ->assertOk()
            ->assertJsonCount(0, 'data.rows');
    }
}
