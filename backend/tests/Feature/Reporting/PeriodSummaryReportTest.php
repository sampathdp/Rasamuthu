<?php

namespace Tests\Feature\Reporting;

use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class PeriodSummaryReportTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->cashAccountId();
    }

    private function postedInvoice(string $saleType): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '60.00');

        return app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']], $saleType));
    }

    public function test_it_groups_sales_and_collections_by_day_and_by_month(): void
    {
        $this->postedInvoice('cash');
        $date = $this->postedInvoice('credit')->invoice_date->toDateString();
        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view_all', 'collections.receipts.view_all']);
        $query = "/api/v1/reports/period-summary?date_from={$date}&date_to={$date}&group_by=";

        $this->getJson($query.'day')
            ->assertOk()
            ->assertJsonPath('data.rows.0.period', $date)
            ->assertJsonPath('data.rows.0.invoice_count', 2)
            ->assertJsonPath('data.rows.0.total_sales', '2000.00')
            ->assertJsonPath('data.rows.0.total_collections', '1000.00')
            ->assertJsonPath('data.totals.cash_sales', '1000.00')
            ->assertJsonPath('data.totals.credit_sales', '1000.00');

        $this->getJson($query.'month')
            ->assertOk()
            ->assertJsonPath('data.rows.0.period', substr($date, 0, 7))
            ->assertJsonPath('data.totals.total_sales', '2000.00');
    }

    public function test_a_user_without_view_all_sees_nothing_and_an_unknown_grouping_is_rejected(): void
    {
        $this->postedInvoice('cash');
        Sanctum::actingAs($this->userWithPermissions(['reports.sales.view']));

        $this->getJson('/api/v1/reports/period-summary?date_from=2020-01-01&date_to=2099-12-31&group_by=month')
            ->assertOk()
            ->assertJsonPath('data.rows', [])
            ->assertJsonPath('data.totals.total_sales', '0.00');

        $this->getJson('/api/v1/reports/period-summary?date_from=2020-01-01&date_to=2099-12-31&group_by=year')->assertUnprocessable();
    }
}
