<?php

namespace Tests\Feature\Pricing;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Pricing\Data\PriceResolution;
use App\Modules\Pricing\Services\PriceResolutionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Prices are SYNTHETIC TEST FIXTURES.
 */
class PriceResolutionTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, UsesSeededDatabase;

    private PriceResolutionService $resolution;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->resolution = app(PriceResolutionService::class);
    }

    public function test_standard_price_comes_from_the_default_list_with_an_explanation(): void
    {
        $product = $this->unpricedProduct();
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');

        $result = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05');

        $this->assertTrue($result->found());
        $this->assertSame('100.0000', (string) $result->price?->price);
        $this->assertSame(PriceResolution::RULE_DEFAULT_PRICE_LIST, $result->rule);
        $this->assertSame(['document_price_list', 'customer_price_list', 'customer_category_price_list', 'default_price_list'], array_column($result->steps, 'step'));
        $this->assertSame('disabled', $result->steps[2]['outcome']);
        $this->assertSame('price_found', $result->steps[3]['outcome']);
    }

    public function test_customer_price_list_wins_over_the_default_and_the_document_list_wins_over_both(): void
    {
        $product = $this->unpricedProduct();
        $customerList = $this->priceList('KEY');
        $promoList = $this->priceList('PROMO');
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');
        $this->priceRecord($product, $customerList, '90.0000', '2026-01-01');
        $this->priceRecord($product, $promoList, '80.0000', '2026-01-01');
        $customer = $this->customer(['price_list_id' => $customerList->id]);

        $forCustomer = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', null, $customer);
        $this->assertSame('90.0000', (string) $forCustomer->price?->price);
        $this->assertSame(PriceResolution::RULE_CUSTOMER_PRICE_LIST, $forCustomer->rule);

        $onDocument = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', $promoList->id, $customer);
        $this->assertSame('80.0000', (string) $onDocument->price?->price);
        $this->assertSame(PriceResolution::RULE_DOCUMENT_PRICE_LIST, $onDocument->rule);
    }

    public function test_missing_price_on_the_selected_list_is_not_found_unless_fallback_is_enabled(): void
    {
        $product = $this->unpricedProduct();
        $customerList = $this->priceList('KEY');
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');
        $customer = $this->customer(['price_list_id' => $customerList->id]);

        $result = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', null, $customer);
        $this->assertFalse($result->found(), 'No fallback is assumed by default.');
        $this->assertSame('no_price', $result->steps[array_key_last($result->steps)]['outcome']);

        config(['erp.pricing.fall_back_to_default_price_list' => true]);
        $fallback = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', null, $customer);
        $this->assertSame('100.0000', (string) $fallback->price?->price);
        $this->assertSame(PriceResolution::RULE_DEFAULT_PRICE_LIST_FALLBACK, $fallback->rule);
    }

    public function test_customer_category_price_list_is_used_only_when_enabled(): void
    {
        $product = $this->unpricedProduct();
        $categoryList = $this->priceList('OUTLET');
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');
        $this->priceRecord($product, $categoryList, '95.0000', '2026-01-01');
        $categoryId = DB::table('customer_categories')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'OUTLET', 'name' => 'Outlets', 'default_price_list_id' => $categoryList->id,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customer = $this->customer(['customer_category_id' => $categoryId]);

        $this->assertSame('100.0000', (string) $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', null, $customer)->price?->price);

        config(['erp.pricing.use_customer_category_price_list' => true]);
        $result = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', null, $customer);
        $this->assertSame('95.0000', (string) $result->price?->price);
        $this->assertSame(PriceResolution::RULE_CUSTOMER_CATEGORY_PRICE_LIST, $result->rule);
    }

    public function test_effective_dates_expired_and_inactive_prices(): void
    {
        $product = $this->unpricedProduct();
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01', '2026-06-30');
        $this->priceRecord($product, $this->retailList(), '110.0000', '2026-07-01', '2026-11-30');
        $this->priceRecord($product, $this->retailList(), '120.0000', '2026-12-01', null, ['is_active' => false]);
        $unit = (int) $product->base_unit_id;

        $this->assertSame('100.0000', (string) $this->resolution->resolve($product->id, $unit, '2026-06-30')->price?->price);
        $this->assertSame('110.0000', (string) $this->resolution->resolve($product->id, $unit, '2026-07-01')->price?->price, 'Historical lookup.');
        $this->assertFalse($this->resolution->resolve($product->id, $unit, '2026-12-05')->found(), 'Expired and inactive prices never apply.');
        $this->assertFalse($this->resolution->resolve($product->id, $unit, '2025-12-31')->found());
    }

    public function test_inactive_selected_list_is_not_used_and_not_silently_replaced(): void
    {
        $product = $this->unpricedProduct();
        $inactive = $this->priceList('OLD', ['is_active' => false]);
        $this->priceRecord($product, $inactive, '50.0000', '2026-01-01');
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');

        $result = $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05', $inactive->id);

        $this->assertFalse($result->found());
        $this->assertSame('price_list_inactive', $result->steps[array_key_last($result->steps)]['outcome']);
    }

    public function test_overlapping_active_records_are_rejected_as_ambiguous(): void
    {
        $product = $this->unpricedProduct();
        $this->priceRecord($product, $this->retailList(), '100.0000', '2026-01-01');
        $this->priceRecord($product, $this->retailList(), '105.0000', '2026-06-01');

        try {
            $this->resolution->resolve($product->id, (int) $product->base_unit_id, '2026-12-05');
            $this->fail('Ambiguous prices must not be resolved by guessing.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('PRICE_AMBIGUOUS', $exception->errorCode);
        }
    }

    public function test_lookup_endpoint_explains_the_rule_and_reports_missing_prices(): void
    {
        $this->actingWithPermissions(['pricing.view', 'master_data.customers.view_all']);
        $product = $this->unpricedProduct();
        $customerList = $this->priceList('KEY');
        $this->priceRecord($product, $customerList, '90.0000', '2026-01-01');
        $customer = $this->customer(['price_list_id' => $customerList->id]);

        $this->getJson("/api/v1/pricing/price-lookup?product_id={$product->ulid}&customer_id={$customer->ulid}&date=2026-12-05")
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.rule', 'customer_price_list')
            ->assertJsonPath('data.price_list.code', 'KEY')
            ->assertJsonPath('data.price.price', '90.0000')
            ->assertJsonPath('data.price.currency_code', 'LKR');

        $this->getJson("/api/v1/pricing/price-lookup?product_id={$product->ulid}&date=2026-12-05")
            ->assertOk()
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.price', null)
            ->assertJsonPath('data.steps.3.outcome', 'no_price');
    }

    public function test_representative_cannot_look_up_prices_for_another_representatives_customer(): void
    {
        $user = $this->representativeUser(['pricing.view']);
        Sanctum::actingAs($user);
        $other = $this->customer(['default_sales_representative_id' => $this->representative()->id]);
        $product = $this->unpricedProduct();

        $this->getJson("/api/v1/pricing/price-lookup?product_id={$product->ulid}&customer_id={$other->ulid}")->assertNotFound();
    }
}
