<?php

namespace Tests\Feature\Pricing;

use App\Modules\Products\Models\ProductPrice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Prices are SYNTHETIC TEST FIXTURES.
 */
class ProductPriceApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MANAGE = ['pricing.view', 'pricing.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        $product = $overrides['product'] ?? $this->unpricedProduct();
        unset($overrides['product']);

        return $overrides + [
            'price_list_id' => $this->retailList()->ulid,
            'product_id' => $product->ulid,
            'unit_id' => $this->ulidOf('units_of_measure', (int) $product->base_unit_id),
            'price' => '250.00',
            'minimum_price' => '200',
            'effective_from' => '2026-12-01',
        ];
    }

    public function test_price_is_created_with_public_references_and_the_list_currency(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->unpricedProduct();

        $response = $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product]))
            ->assertCreated()
            ->assertJsonPath('data.product.id', $product->ulid)
            ->assertJsonPath('data.price_list.code', 'RETAIL')
            ->assertJsonPath('data.currency_code', 'LKR')
            ->assertJsonPath('data.prices_include_tax', false)
            ->assertJsonPath('data.price', '250.0000')
            ->assertJsonPath('data.minimum_price', '200.0000')
            ->assertJsonPath('data.effective_to', null)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonMissingPath('data.product_id')
            ->assertJsonMissingPath('data.price_list_id');

        $this->assertSame(26, strlen((string) $response->json('data.id')));
        $this->assertAudited('product_price_created', (int) ProductPrice::query()->where('ulid', $response->json('data.id'))->value('id'));
    }

    public function test_overlapping_active_periods_are_rejected_and_supersede_ends_the_previous_price(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->unpricedProduct();
        $first = $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');

        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'effective_from' => '2027-01-01']))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_PERIOD_OVERLAP')
            ->assertJsonPath('error.details.conflicting_prices.0.id', $first->ulid);

        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'effective_from' => '2027-01-01', 'supersede' => true]))
            ->assertCreated();

        $this->assertSame('2026-12-31', $first->refresh()->effective_to?->toDateString());
        $this->assertAudited('product_price_superseded', (int) $first->id);
        $this->assertSame(2, ProductPrice::query()->where('product_id', $product->id)->where('is_active', true)->count());
    }

    public function test_supersede_cannot_cut_a_period_it_does_not_fully_replace(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->unpricedProduct();
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');

        $this->postJson('/api/v1/pricing/prices', $this->payload([
            'product' => $product, 'effective_from' => '2027-01-01', 'effective_to' => '2027-01-31', 'supersede' => true,
        ]))->assertStatus(409)->assertJsonPath('error.code', 'PRICE_PERIOD_OVERLAP');
    }

    public function test_charged_price_is_locked_and_cannot_be_superseded_before_its_last_use(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');
        app(SalesInvoiceService::class)->post($this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '1']], 'cash'));
        $price = ProductPrice::query()->where('product_id', $product->id)->firstOrFail();

        $this->patchJson("/api/v1/pricing/prices/{$price->ulid}", ['price' => '120.00'])
            ->assertStatus(409)->assertJsonPath('error.code', 'PRICE_IN_USE')->assertJsonPath('error.details.last_used_on', '2026-12-05');
        $this->patchJson("/api/v1/pricing/prices/{$price->ulid}", ['effective_to' => '2026-12-04'])
            ->assertStatus(409)->assertJsonPath('error.code', 'PRICE_IN_USE');
        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'effective_from' => '2026-12-05', 'supersede' => true]))
            ->assertStatus(409)->assertJsonPath('error.code', 'PRICE_IN_USE');

        $this->patchJson("/api/v1/pricing/prices/{$price->ulid}", ['effective_to' => '2026-12-05', 'notes' => 'Closed after last sale'])
            ->assertOk()->assertJsonPath('data.effective_to', '2026-12-05');
        $this->assertSame('100.0000', (string) $price->refresh()->price);
    }

    public function test_unused_price_can_be_corrected_and_the_change_is_audited(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->unpricedProduct();
        $price = $this->priceRecord($product, $this->retailList(), '100.0000', '2027-01-01');

        $this->patchJson("/api/v1/pricing/prices/{$price->ulid}", ['price' => '105.50', 'minimum_price' => '90'])
            ->assertOk()->assertJsonPath('data.price', '105.5000')->assertJsonPath('data.period_status', 'scheduled');

        $audit = $this->assertAudited('product_price_updated', (int) $price->id);
        $this->assertStringContainsString('105.5', (string) $audit->new_values);
    }

    public function test_invalid_amounts_units_and_inactive_lists_are_rejected(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->unpricedProduct();

        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'price' => '100', 'minimum_price' => '150']))
            ->assertStatus(422)->assertJsonPath('error.code', 'MINIMUM_PRICE_ABOVE_PRICE');
        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'unit_id' => $this->publicId('units_of_measure', 'L')]))
            ->assertStatus(422)->assertJsonPath('error.code', 'UNIT_NOT_CONVERTIBLE');
        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'price' => '-1', 'effective_to' => '2026-01-01']))
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['price', 'effective_to'], 'error.details');

        $inactive = $this->priceList('OLD', ['is_active' => false]);
        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'price_list_id' => $inactive->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors(['price_list_id'], 'error.details');
    }

    public function test_deactivated_price_is_kept_in_history_and_reactivation_rechecks_overlaps(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->unpricedProduct();
        $old = $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');

        $this->postJson("/api/v1/pricing/prices/{$old->ulid}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'effective_from' => '2026-06-01']))->assertCreated();
        $this->postJson("/api/v1/pricing/prices/{$old->ulid}/activate")->assertStatus(409)->assertJsonPath('error.code', 'PRICE_PERIOD_OVERLAP');

        $history = $this->getJson("/api/v1/pricing/products/{$product->ulid}/price-history")->assertOk();
        $this->assertCount(2, $history->json('data'));
        $this->assertSame(['2026-06-01', '2026-01-01'], array_column($history->json('data'), 'effective_from'));
        $this->assertAudited('product_price_deactivated', (int) $old->id);
    }

    public function test_price_list_filters_and_search(): void
    {
        $this->actingWithPermissions(['pricing.view']);
        $chilli = $this->unpricedProduct(['code' => 'FG-CHILLI', 'name' => 'Chilli powder']);
        $curry = $this->unpricedProduct(['code' => 'FG-CURRY', 'name' => 'Curry powder']);
        $this->priceRecord($chilli, $this->retailList(), '100.0000', '2026-01-01', '2026-06-30');
        $this->priceRecord($chilli, $this->retailList(), '110.0000', '2026-07-01');
        $this->priceRecord($curry, $this->retailList(), '90.0000', '2026-01-01');

        $this->assertCount(1, $this->getJson('/api/v1/pricing/prices?search=chilli&effective_on=2026-03-01')->assertOk()->json('data'));
        $this->assertSame('110.0000', $this->getJson('/api/v1/pricing/prices?search=chilli&effective_on=2026-12-01')->json('data.0.price'));
        $this->assertCount(2, $this->getJson("/api/v1/pricing/prices?product_id={$chilli->ulid}")->json('data'));
        $this->getJson('/api/v1/pricing/prices?sort=id')->assertStatus(422);
    }

    public function test_view_permission_cannot_write_and_no_permission_cannot_read(): void
    {
        $this->actingWithPermissions(['pricing.view']);
        $this->postJson('/api/v1/pricing/prices', $this->payload())->assertForbidden();

        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/pricing/prices')->assertForbidden();
        $this->getJson('/api/v1/pricing/price-lookup?product_id='.$this->unpricedProduct()->ulid)->assertForbidden();
    }

    public function test_price_change_never_alters_a_posted_invoice_and_history_still_returns_the_charged_price(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '2']], 'cash'));
        $before = DB::table('sales_invoice_items')->where('sales_invoice_id', $invoice->id)->first();

        $this->postJson('/api/v1/pricing/prices', $this->payload(['product' => $product, 'price' => '130', 'minimum_price' => '0', 'effective_from' => '2026-12-10', 'supersede' => true]))
            ->assertCreated();

        $this->assertEquals($before, DB::table('sales_invoice_items')->where('sales_invoice_id', $invoice->id)->first());
        $this->assertSame('200.00', (string) $invoice->refresh()->grand_total);
        $this->getJson("/api/v1/pricing/price-lookup?product_id={$product->ulid}&date=2026-12-05")->assertOk()->assertJsonPath('data.price.price', '100.0000');
        $this->getJson("/api/v1/pricing/price-lookup?product_id={$product->ulid}&date=2026-12-10")->assertOk()->assertJsonPath('data.price.price', '130.0000');
    }
}
