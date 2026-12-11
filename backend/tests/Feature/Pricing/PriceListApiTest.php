<?php

namespace Tests\Feature\Pricing;

use App\Modules\Products\Models\PriceList;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class PriceListApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_price_list_is_created_in_the_base_currency_and_other_currencies_are_refused(): void
    {
        $this->actingWithPermissions(['pricing.view', 'pricing.manage']);

        $this->postJson('/api/v1/pricing/price-lists', ['code' => 'WHOLESALE', 'name' => 'Wholesale', 'prices_include_tax' => true])
            ->assertCreated()
            ->assertJsonPath('data.currency_code', 'LKR')
            ->assertJsonPath('data.prices_include_tax', true)
            ->assertJsonPath('data.is_default', false)
            ->assertJsonPath('data.prices_count', 0);
        $this->assertAudited('price_list_created');

        DB::table('currencies')->insertOrIgnore(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $this->postJson('/api/v1/pricing/price-lists', ['code' => 'EXPORT', 'name' => 'Export', 'currency_code' => 'USD'])
            ->assertStatus(422)->assertJsonPath('error.code', 'CURRENCY_NOT_SUPPORTED');
    }

    public function test_tax_convention_is_locked_once_the_list_holds_prices(): void
    {
        $this->actingWithPermissions(['pricing.view', 'pricing.manage']);
        $list = $this->priceList('DEALER');
        $this->patchJson("/api/v1/pricing/price-lists/{$list->ulid}", ['prices_include_tax' => true])->assertOk();

        $this->priceRecord($this->unpricedProduct(), $list, '10.0000', '2026-01-01');
        $this->patchJson("/api/v1/pricing/price-lists/{$list->ulid}", ['prices_include_tax' => false])
            ->assertStatus(409)->assertJsonPath('error.code', 'PRICE_LIST_HAS_PRICES');
        $this->patchJson("/api/v1/pricing/price-lists/{$list->ulid}", ['name' => 'Dealer list'])->assertOk()->assertJsonPath('data.name', 'Dealer list');
    }

    public function test_exactly_one_default_list_and_the_default_cannot_be_deactivated(): void
    {
        $this->actingWithPermissions(['pricing.view', 'pricing.manage']);
        $retail = $this->retailList();
        $dealer = $this->priceList('DEALER');

        $this->postJson("/api/v1/pricing/price-lists/{$retail->ulid}/deactivate")->assertStatus(409)->assertJsonPath('error.code', 'PRICE_LIST_IS_DEFAULT');
        $this->postJson("/api/v1/pricing/price-lists/{$dealer->ulid}/make-default")->assertOk()->assertJsonPath('data.is_default', true);

        $this->assertFalse($retail->refresh()->is_default);
        $this->assertSame(1, PriceList::query()->where('is_default', true)->count());
        $this->assertAudited('price_list_default_changed', (int) $dealer->id);
        $this->postJson("/api/v1/pricing/price-lists/{$retail->ulid}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("/api/v1/pricing/price-lists/{$retail->ulid}/make-default")->assertStatus(422)->assertJsonPath('error.code', 'PRICE_LIST_INACTIVE');
    }

    public function test_list_assigned_to_active_customers_cannot_be_deactivated(): void
    {
        $this->actingWithPermissions(['pricing.view', 'pricing.manage']);
        $list = $this->priceList('KEY');
        $this->customer(['price_list_id' => $list->id]);

        $this->postJson("/api/v1/pricing/price-lists/{$list->ulid}/deactivate")
            ->assertStatus(409)->assertJsonPath('error.code', 'PRICE_LIST_IN_USE')->assertJsonPath('error.details.customers', 1);
    }

    public function test_pricing_view_cannot_maintain_lists(): void
    {
        $this->actingWithPermissions(['pricing.view']);
        $this->getJson('/api/v1/pricing/price-lists')->assertOk()->assertJsonPath('data.0.code', 'RETAIL');
        $this->postJson('/api/v1/pricing/price-lists', ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->postJson("/api/v1/pricing/price-lists/{$this->retailList()->ulid}/make-default")->assertForbidden();
    }
}
