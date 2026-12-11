<?php

namespace Tests\Feature\Sales;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Tax\Services\TaxCalculator;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Credit limits, prices and terms are SYNTHETIC TEST FIXTURES, not credit policy.
 */
class CommercialControlsTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_credit_check_reports_each_decision(): void
    {
        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all']);
        $cashOnly = $this->customer();
        $limited = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '1000.00', 'credit_days' => 14]);

        $this->getJson("/api/v1/commercial/customers/{$cashOnly->ulid}/credit-check?amount=10")->assertOk()
            ->assertJsonPath('data.decision', 'not_allowed');
        $this->getJson("/api/v1/commercial/customers/{$limited->ulid}/credit-check?amount=999.99")->assertOk()
            ->assertJsonPath('data.decision', 'allowed')
            ->assertJsonPath('data.available_credit', '1000.00')
            ->assertJsonPath('data.exposure', '999.99');
        $this->getJson("/api/v1/commercial/customers/{$limited->ulid}/credit-check?amount=1000.01")->assertOk()
            ->assertJsonPath('data.decision', 'requires_override')
            ->assertJsonPath('data.can_override', false);

        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all', 'sales.credit_limit.override']);
        $this->getJson("/api/v1/commercial/customers/{$limited->ulid}/credit-check?amount=1000.01")->assertJsonPath('data.can_override', true);
    }

    public function test_credit_check_counts_open_receivables_and_warns_about_unconfirmed_terms(): void
    {
        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all']);
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');
        $customer = $this->customer([
            'is_credit_allowed' => true, 'credit_limit' => '500.00', 'credit_days' => 10,
            'payment_term_id' => DB::table('payment_terms')->where('code', 'CR14')->value('id'),
        ]);
        app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '3']]));

        $this->getJson("/api/v1/commercial/customers/{$customer->ulid}/credit-check?amount=250")->assertOk()
            ->assertJsonPath('data.outstanding_balance', '300.00')
            ->assertJsonPath('data.exposure', '550.00')
            ->assertJsonPath('data.available_credit', '200.00')
            ->assertJsonPath('data.decision', 'requires_override')
            ->assertJsonPath('data.payment_term.code', 'CR14')
            ->assertJsonPath('data.warnings.0.code', 'CREDIT_DAYS_DIFFER_FROM_PAYMENT_TERM');
    }

    public function test_credit_override_at_posting_needs_the_permission_and_is_audited(): void
    {
        $product = $this->product('1000.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '500');
        $customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '1500.00', 'credit_days' => 14]);

        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.post']));
        try {
            app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '2']]));
            $this->fail('Credit limit exceeded without override permission.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('CREDIT_LIMIT_EXCEEDED', $exception->errorCode);
        }

        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.post', 'sales.credit_limit.override']));
        app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '2']]));
        $this->assertAudited('credit_limit_overridden', (int) $customer->id);
    }

    public function test_representative_cannot_check_credit_of_another_representatives_customer(): void
    {
        $user = $this->representativeUser(['master_data.customers.view']);
        Sanctum::actingAs($user);
        $other = $this->customer(['default_sales_representative_id' => $this->representative()->id]);

        $this->getJson("/api/v1/commercial/customers/{$other->ulid}/credit-check")->assertNotFound();
    }

    public function test_product_eligibility_explains_what_blocks_a_sale_or_purchase(): void
    {
        $this->actingWithPermissions(['pricing.view']);
        $sellable = $this->product('100.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $unpriced = $this->unpricedProduct(['is_purchasable' => false, 'tax_category_id' => null]);
        $inactive = $this->product('100.0000', ['status' => 'inactive']);

        $this->getJson("/api/v1/commercial/products/{$sellable->ulid}/eligibility?date=2026-12-05")->assertOk()
            ->assertJsonPath('data.can_sell', true)
            ->assertJsonPath('data.can_purchase', true)
            ->assertJsonPath('data.price.price', '100.0000')
            ->assertJsonPath('data.price.rule', 'default_price_list');
        $this->getJson("/api/v1/commercial/products/{$unpriced->ulid}/eligibility?date=2026-12-05")->assertOk()
            ->assertJsonPath('data.can_sell', false)
            ->assertJsonPath('data.sale_blocked_by', ['PRICE_NOT_FOUND'])
            ->assertJsonPath('data.purchase_blocked_by', ['PRODUCT_NOT_PURCHASABLE'])
            ->assertJsonPath('data.warnings', ['NO_TAX_CATEGORY']);
        $this->getJson("/api/v1/commercial/products/{$inactive->ulid}/eligibility?date=2026-12-05")->assertOk()
            ->assertJsonPath('data.sale_blocked_by.0', 'PRODUCT_NOT_ACTIVE')
            ->assertJsonPath('data.can_purchase', false);

        DB::table('tax_categories')->where('code', 'STANDARD')->update(['requires_tax_rate' => true]);
        app(TaxCalculator::class)->flushCache();
        $this->getJson("/api/v1/commercial/products/{$sellable->ulid}/eligibility?date=2026-12-05")
            ->assertJsonPath('data.sale_blocked_by', ['TAX_RATE_NOT_CONFIGURED']);
    }

    public function test_commercial_configuration_shows_the_rules_in_force_and_open_decisions(): void
    {
        $this->actingWithPermissions(['pricing.view']);

        $this->getJson('/api/v1/commercial/configuration')->assertOk()
            ->assertJsonPath('data.pricing.resolution_order', ['document_price_list', 'customer_price_list', 'default_price_list'])
            ->assertJsonPath('data.pricing.fall_back_to_default_price_list', false)
            ->assertJsonPath('data.pricing.default_price_list.code', 'RETAIL')
            ->assertJsonPath('data.discounts.active_limits_today', 0)
            ->assertJsonPath('data.tax.require_independent_approval', true)
            ->assertJsonPath('data.tax.approved_rates', 0)
            ->assertJsonStructure(['data' => ['pending_business_decisions' => ['price_list_priority', 'credit_override_authority', 'tax_rates']]]);
    }

    public function test_unauthorised_users_cannot_change_commercial_configuration(): void
    {
        $this->actingWithPermissions(['pricing.view', 'tax.view', 'master_data.customers.view']);
        $list = $this->retailList();

        $this->patchJson("/api/v1/pricing/price-lists/{$list->ulid}", ['name' => 'Changed'])->assertForbidden();
        $this->postJson('/api/v1/pricing/discount-limits', ['code' => 'X', 'name' => 'X', 'max_discount_percent' => '5', 'effective_from' => '2026-12-01'])->assertForbidden();
        $this->postJson('/api/v1/tax/categories', ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->assertSame('Retail', $list->refresh()->name);
    }
}
