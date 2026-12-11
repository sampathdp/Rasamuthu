<?php

namespace Tests\Feature\Pricing;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Pricing\Models\DiscountLimit;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\SalesInvoice;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Discount limits and prices are SYNTHETIC TEST FIXTURES, not business policy.
 */
class DiscountLimitTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Product $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->item = $this->product('100.0000');
    }

    private function limit(array $attributes): DiscountLimit
    {
        return DiscountLimit::query()->create($attributes + [
            'code' => 'L'.random_int(1000, 9999), 'name' => 'Synthetic limit', 'effective_from' => '2026-01-01', 'is_active' => true,
        ]);
    }

    private function draft(array $line, ?Customer $customer = null, array $overrides = []): SalesInvoice
    {
        return $this->draftInvoice($customer ?? $this->customer(), $this->warehouse(), [['product' => $this->item, 'quantity' => '10'] + $line], 'cash', $overrides);
    }

    private function assertRejected(callable $callback, string $code): void
    {
        try {
            $callback();
            $this->fail("Expected {$code}.");
        } catch (BusinessRuleException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }

    public function test_without_configured_limits_discounts_behave_as_before(): void
    {
        $invoice = $this->draft(['discount_percent' => '50']);

        $this->assertSame('500.00', (string) $invoice->grand_total);
    }

    public function test_percentage_and_amount_limits_are_enforced_on_draft_creation(): void
    {
        $this->limit(['max_discount_percent' => '10']);
        $this->assertSame('910.00', (string) $this->draft(['discount_percent' => '9'])->grand_total);
        $this->assertRejected(fn () => $this->draft(['discount_percent' => '10.5']), 'DISCOUNT_LIMIT_EXCEEDED');

        $this->limit(['product_id' => $this->item->id, 'max_discount_amount' => '50.00']);
        $this->assertRejected(fn () => $this->draft(['discount_amount' => '60.00']), 'DISCOUNT_LIMIT_EXCEEDED');
        $this->assertSame('950.00', (string) $this->draft(['discount_amount' => '50.00'])->grand_total);
    }

    public function test_every_applicable_limit_applies_so_the_strictest_decides(): void
    {
        $key = $this->customer();
        $this->limit(['max_discount_percent' => '10']);
        $this->limit(['customer_id' => $key->id, 'max_discount_percent' => '5']);

        $this->assertRejected(fn () => $this->draft(['discount_percent' => '8'], $key), 'DISCOUNT_LIMIT_EXCEEDED');
        $this->assertSame('920.00', (string) $this->draft(['discount_percent' => '8'])->grand_total, 'The customer limit does not apply to other customers.');
    }

    public function test_invoice_level_discount_counts_towards_the_line_limit(): void
    {
        $this->limit(['max_discount_percent' => '10']);

        $this->assertRejected(fn () => $this->draft(['discount_percent' => '5'], null, ['invoice_discount_amount' => '60.00']), 'DISCOUNT_LIMIT_EXCEEDED');
    }

    public function test_inactive_and_out_of_period_limits_are_ignored(): void
    {
        $this->limit(['max_discount_percent' => '1', 'is_active' => false]);
        $this->limit(['max_discount_percent' => '1', 'effective_from' => '2027-01-01']);
        $this->limit(['max_discount_percent' => '1', 'effective_from' => '2025-01-01', 'effective_to' => '2026-11-30']);

        $this->assertSame('800.00', (string) $this->draft(['discount_percent' => '20'])->grand_total);
    }

    public function test_override_permission_allows_exceeding_and_is_audited(): void
    {
        $this->limit(['max_discount_percent' => '10']);
        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.create']));
        $this->assertRejected(fn () => $this->draft(['discount_percent' => '20']), 'DISCOUNT_LIMIT_EXCEEDED');

        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.create', 'sales.discounts.override']));
        $invoice = $this->draft(['discount_percent' => '20']);

        $this->assertSame('800.00', (string) $invoice->grand_total);
        $audit = $this->assertAudited('discount_limit_overridden', (int) $invoice->id);
        $this->assertStringContainsString('percent_exceeded', (string) $audit->new_values);
    }

    public function test_limits_are_maintained_through_the_api_with_audit_and_permissions(): void
    {
        $this->actingWithPermissions(['pricing.view']);
        $this->postJson('/api/v1/pricing/discount-limits', ['code' => 'GEN', 'name' => 'General', 'max_discount_percent' => '10', 'effective_from' => '2026-12-01'])->assertForbidden();

        $this->actingWithPermissions(['pricing.view', 'pricing.discounts.manage']);
        $this->postJson('/api/v1/pricing/discount-limits', ['code' => 'EMPTY', 'name' => 'No values', 'effective_from' => '2026-12-01'])
            ->assertStatus(422)->assertJsonPath('error.code', 'DISCOUNT_LIMIT_EMPTY');

        $id = $this->postJson('/api/v1/pricing/discount-limits', [
            'code' => 'PRD', 'name' => 'Product cap', 'product_id' => $this->item->ulid, 'max_discount_percent' => '7.5', 'effective_from' => '2026-12-01',
        ])->assertCreated()
            ->assertJsonPath('data.product.id', $this->item->ulid)
            ->assertJsonPath('data.max_discount_percent', '7.5000')
            ->assertJsonPath('data.customer', null)
            ->json('data.id');

        $this->patchJson("/api/v1/pricing/discount-limits/{$id}", ['max_discount_amount' => '25'])->assertOk()->assertJsonPath('data.max_discount_amount', '25.00');
        $this->postJson("/api/v1/pricing/discount-limits/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertAudited('discount_limit_created');
        $this->assertAudited('discount_limit_updated');
        $this->assertAudited('discount_limit_deactivated');
    }

    public function test_discount_check_endpoint_previews_the_rule(): void
    {
        $this->limit(['code' => 'GEN', 'max_discount_percent' => '10']);
        $this->actingWithPermissions(['pricing.view']);

        $this->postJson('/api/v1/pricing/discount-check', ['product_id' => $this->item->ulid, 'gross_amount' => '1000', 'discount_percent' => '12.5', 'date' => '2026-12-05'])
            ->assertOk()
            ->assertJsonPath('data.discount_amount', '125.00')
            ->assertJsonPath('data.discount_percent', '12.5000')
            ->assertJsonPath('data.within_limits', false)
            ->assertJsonPath('data.violations.0.limit', 'GEN')
            ->assertJsonPath('data.can_override', false);

        $this->postJson('/api/v1/pricing/discount-check', ['product_id' => $this->item->ulid, 'gross_amount' => '1000', 'discount_amount' => '100', 'date' => '2026-12-05'])
            ->assertOk()->assertJsonPath('data.within_limits', true);
    }
}
