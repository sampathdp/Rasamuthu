<?php

namespace Tests\Feature\Reporting;

use App\Modules\AccessControl\Support\PermissionRegistry;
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
    private function postedInvoice(string $saleType): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '60.00');

        return app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']], $saleType));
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
