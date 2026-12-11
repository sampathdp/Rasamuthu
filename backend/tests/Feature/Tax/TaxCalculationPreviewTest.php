<?php

namespace Tests\Feature\Tax;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Tax\Services\TaxCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Every rate in this file is a SYNTHETIC TEST FIXTURE chosen to make the arithmetic visible. None
 * is a statement about Sri Lankan tax law, and none is a default.
 */
class TaxCalculationPreviewTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->actingWithPermissions(['tax.view']);
    }

    private function preview(array $input): TestResponse
    {
        return $this->postJson('/api/v1/tax/calculate', $input + [
            'tax_category_id' => $this->publicId('tax_categories', 'STANDARD'),
            'date' => '2026-12-05',
        ]);
    }

    public function test_exclusive_calculation_breakdown(): void
    {
        $rateId = $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');

        $this->preview(['amount' => '1000'])->assertOk()
            ->assertJsonPath('data.status', 'configured')
            ->assertJsonPath('data.net_amount', '1000.00')
            ->assertJsonPath('data.tax_amount', '100.00')
            ->assertJsonPath('data.gross_amount', '1100.00')
            ->assertJsonPath('data.components.0.tax_type.code', 'VAT')
            ->assertJsonPath('data.components.0.tax_rate_id', $this->ulidOf('tax_rates', $rateId))
            ->assertJsonPath('data.components.0.rate', '10.0000')
            ->assertJsonPath('data.components.0.taxable_basis', 'net')
            ->assertJsonPath('data.components.0.effective_from', '2026-01-01');
    }

    public function test_inclusive_calculation_splits_the_gross_exactly(): void
    {
        $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');

        $response = $this->preview(['amount' => '99.99', 'amount_includes_tax' => true])->assertOk()
            ->assertJsonPath('data.gross_amount', '99.99')
            ->assertJsonPath('data.net_amount', '90.90')
            ->assertJsonPath('data.tax_amount', '9.09');

        $this->assertStringContainsString('last component absorbs', (string) $response->json('data.rounding'));
    }

    public function test_multiple_taxes_with_compounding_show_their_taxable_basis(): void
    {
        $this->syntheticTaxRate('SSCL', 'STANDARD', '2.0000', '2026-01-01');
        $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');
        DB::table('tax_types')->where('code', 'VAT')->update(['is_compound' => true]);

        $this->preview(['amount' => '1000'])->assertOk()
            ->assertJsonPath('data.components.0.tax_type.code', 'SSCL')
            ->assertJsonPath('data.components.0.tax_amount', '20.00')
            ->assertJsonPath('data.components.1.tax_type.code', 'VAT')
            ->assertJsonPath('data.components.1.taxable_basis', 'net_plus_previous_taxes')
            ->assertJsonPath('data.components.1.taxable_amount', '1020.00')
            ->assertJsonPath('data.components.1.tax_amount', '102.00')
            ->assertJsonPath('data.gross_amount', '1122.00');

        DB::table('tax_types')->where('code', 'VAT')->update(['is_compound' => false]);
        app(TaxCalculator::class)->flushCache();
        $this->preview(['amount' => '1000'])->assertOk()
            ->assertJsonPath('data.components.1.taxable_basis', 'net')
            ->assertJsonPath('data.gross_amount', '1120.00');
    }

    public function test_missing_rate_is_reported_and_never_replaced_by_a_default(): void
    {
        $this->preview(['amount' => '1000'])->assertOk()
            ->assertJsonPath('data.status', 'no_rate_in_effect')
            ->assertJsonPath('data.tax_amount', '0.00');

        DB::table('tax_categories')->where('code', 'STANDARD')->update(['requires_tax_rate' => true]);
        app(TaxCalculator::class)->flushCache();

        $this->preview(['amount' => '1000'])->assertStatus(422)->assertJsonPath('error.code', 'TAX_RATE_NOT_CONFIGURED')
            ->assertJsonPath('error.details.tax_category', 'STANDARD');
        $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01', approved: false);
        app(TaxCalculator::class)->flushCache();
        $this->preview(['amount' => '1000'])->assertStatus(422)->assertJsonPath('error.code', 'TAX_RATE_NOT_CONFIGURED');
    }

    public function test_sales_refuse_a_category_that_requires_a_rate_it_does_not_have(): void
    {
        DB::table('tax_categories')->where('code', 'STANDARD')->update(['requires_tax_rate' => true]);
        $product = $this->product('100.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);

        try {
            $this->draftInvoice($this->customer(), $this->warehouse(), [['product' => $product, 'quantity' => '1']], 'cash');
            $this->fail('A required but missing tax rate must block the sale.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('TAX_RATE_NOT_CONFIGURED', $exception->errorCode);
        }
        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    public function test_preview_by_product_uses_the_product_tax_category(): void
    {
        $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');
        $product = $this->unpricedProduct(['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $untaxed = $this->unpricedProduct(['tax_category_id' => null]);

        $this->postJson('/api/v1/tax/calculate', ['amount' => '200', 'product_id' => $product->ulid, 'date' => '2026-12-05'])
            ->assertOk()->assertJsonPath('data.tax_category.code', 'STANDARD')->assertJsonPath('data.tax_amount', '20.00');
        $this->postJson('/api/v1/tax/calculate', ['amount' => '200', 'product_id' => $untaxed->ulid, 'date' => '2026-12-05'])
            ->assertOk()->assertJsonPath('data.status', 'no_tax_category')->assertJsonPath('data.tax_amount', '0.00');
    }

    public function test_configuration_lookup_reports_each_category(): void
    {
        $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');
        $this->syntheticTaxRate('VAT', 'ZERO_RATED', '0.0000', '2026-01-01', approved: false);
        DB::table('tax_categories')->where('code', 'ZERO_RATED')->update(['requires_tax_rate' => true]);

        $data = collect($this->getJson('/api/v1/tax/configuration?date=2026-12-05')->assertOk()->assertJsonPath('meta.direction', 'sales')->json('data'))
            ->keyBy('tax_category.code');

        $this->assertSame('configured', $data['STANDARD']['status']);
        $this->assertSame('10.0000', $data['STANDARD']['rates'][0]['rate']);
        $this->assertSame('rate_required_but_missing', $data['ZERO_RATED']['status']);
        $this->assertSame(1, $data['ZERO_RATED']['pending_rates_in_effect_on_date']);
        $this->assertSame('no_rate_in_effect', $data['EXEMPT']['status']);
    }

    public function test_posted_tax_is_reproducible_after_rates_change(): void
    {
        $first = $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01', '2026-12-31');
        $product = $this->product('100.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '40');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '3']], 'cash'));
        $storedTaxes = DB::table('sales_invoice_item_taxes')->get();
        $register = DB::table('tax_transactions')->get();

        $this->syntheticTaxRate('VAT', 'STANDARD', '15.0000', '2027-01-01');
        app(TaxCalculator::class)->flushCache();

        $this->assertEquals($storedTaxes, DB::table('sales_invoice_item_taxes')->get());
        $this->assertEquals($register, DB::table('tax_transactions')->get());
        $this->assertSame($first, (int) $storedTaxes[0]->tax_rate_id);
        $recalculated = app(TaxCalculator::class)->calculate('300.00', $this->taxCategoryId('STANDARD'), $invoice->invoice_date->toDateString(), false);
        $this->assertSame((string) $storedTaxes[0]->tax_amount, $recalculated->taxAmount);
        $this->assertSame('330.00', (string) $invoice->grand_total);
        $this->preview(['amount' => '300', 'date' => '2027-01-01'])->assertJsonPath('data.tax_amount', '45.00');
    }
}
