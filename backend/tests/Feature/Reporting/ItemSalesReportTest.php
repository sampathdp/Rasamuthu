<?php

namespace Tests\Feature\Reporting;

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

class ItemSalesReportTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const URL = '/api/v1/reports/item-sales?date_from=2026-12-01&date_to=2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * A posted credit invoice of 10 units at 100.00.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function postedInvoice(array $overrides = []): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '60.00');

        return app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']], 'credit', $overrides));
    }

    public function test_posted_returns_are_deducted_from_the_item(): void
    {
        $invoice = $this->postedInvoice();
        app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '4', 'stock_condition' => 'sellable']],
        ]);
        $this->actingWithPermissions(['reports.sales.view', 'sales.invoices.view_all']);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.sold_quantity', '10.0000')
            ->assertJsonPath('data.rows.0.returned_quantity', '4.0000')
            ->assertJsonPath('data.rows.0.net_sales', '600.00')
            ->assertJsonPath('data.rows.0.returns_total', '400.00');
    }

    public function test_a_representative_only_reports_their_own_items_whatever_they_filter_by(): void
    {
        $other = $this->representative();
        $this->postedInvoice(['sales_representative_id' => $other->id]);
        $user = $this->representativeUser(['reports.sales.view']);
        $this->postedInvoice(['sales_representative_id' => SalesRepresentative::query()->where('user_id', $user->id)->value('id')]);
        Sanctum::actingAs($user);

        $this->getJson(self::URL.'&sales_representative_id='.$other->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.net_sales', '1000.00');
    }

    public function test_a_restricted_user_without_a_representative_sees_nothing(): void
    {
        $this->postedInvoice();
        $this->actingWithPermissions(['reports.sales.view']);

        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data.rows');
    }

    public function test_the_period_cannot_end_before_it_starts(): void
    {
        $this->actingWithPermissions(['reports.sales.view']);

        $this->getJson('/api/v1/reports/item-sales?date_from=2026-12-31&date_to=2026-12-01')->assertUnprocessable();
    }

    public function test_it_needs_the_sales_report_permission(): void
    {
        $this->actingWithPermissions([]);

        $this->getJson(self::URL)->assertForbidden();
    }
}
