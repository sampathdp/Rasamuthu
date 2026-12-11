<?php

namespace Tests\Feature\Tax;

use App\Modules\Tax\Services\TaxCalculator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Rates used here are arbitrary fixtures to exercise the engine; they are not statements
 * about current Sri Lankan tax law.
 */
class TaxCalculatorTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private TaxCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->calculator = app(TaxCalculator::class);
    }

    public function test_no_rates_are_seeded(): void
    {
        $this->assertSame(0, DB::table('tax_rates')->count());

        $result = $this->calculator->calculate('1000.00', $this->taxCategoryId('STANDARD'), '2026-12-05', false);
        $this->assertSame('0.00', $result->taxAmount);
        $this->assertSame('1000.00', $result->grossAmount);
    }

    public function test_rate_is_selected_by_effective_date(): void
    {
        $this->standardTaxRate('VAT', '15.0000', '2025-01-01', '2026-06-30');
        $this->standardTaxRate('VAT', '18.0000', '2026-07-01');
        $category = $this->taxCategoryId('STANDARD');

        $this->assertSame('150.00', $this->calculator->calculate('1000.00', $category, '2026-06-30', false)->taxAmount);
        $this->calculator->flushCache();
        $july = $this->calculator->calculate('1000.00', $category, '2026-07-01', false);
        $this->assertSame('180.00', $july->taxAmount);
        $this->assertSame('18.0000', $july->components[0]->rate);
        $this->assertNotNull($july->components[0]->taxRateId);
        $this->calculator->flushCache();
        $this->assertSame('0.00', $this->calculator->calculate('1000.00', $category, '2024-12-31', false)->taxAmount);
    }

    public function test_inclusive_prices_are_split_and_rounding_never_loses_a_cent(): void
    {
        $this->standardTaxRate('VAT', '18.0000', '2026-01-01');

        $result = $this->calculator->calculate('99.99', $this->taxCategoryId('STANDARD'), '2026-12-05', true);

        $this->assertSame('99.99', $result->grossAmount);
        $this->assertSame('84.74', $result->netAmount);
        $this->assertSame('15.25', $result->taxAmount);
    }

    public function test_multiple_taxes_apply_in_calculation_order_with_compounding(): void
    {
        $this->standardTaxRate('SSCL', '2.5000', '2026-01-01');
        $this->standardTaxRate('VAT', '18.0000', '2026-01-01');
        DB::table('tax_types')->where('code', 'VAT')->update(['is_compound' => true]);

        $result = $this->calculator->calculate('1000.00', $this->taxCategoryId('STANDARD'), '2026-12-05', false);

        $this->assertSame(['SSCL', 'VAT'], array_map(fn ($c) => $c->taxTypeCode, $result->components));
        $this->assertSame('25.00', $result->components[0]->taxAmount);
        $this->assertSame('1025.00', $result->components[1]->taxableAmount);
        $this->assertSame('184.50', $result->components[1]->taxAmount);
        $this->assertSame('1209.50', $result->grossAmount);
    }

    public function test_exempt_category_and_products_without_category_attract_no_tax(): void
    {
        $this->standardTaxRate('VAT', '18.0000', '2026-01-01');

        $this->assertSame('0.00', $this->calculator->calculate('500.00', $this->taxCategoryId('EXEMPT'), '2026-12-05', false)->taxAmount);
        $this->assertSame('0.00', $this->calculator->calculate('500.00', null, '2026-12-05', false)->taxAmount);
    }

    public function test_when_rate_periods_overlap_the_latest_effective_rate_wins(): void
    {
        $this->standardTaxRate('VAT', '15.0000', '2025-01-01');
        $this->standardTaxRate('VAT', '18.0000', '2026-10-01');

        $this->assertSame('180.00', $this->calculator->calculate('1000.00', $this->taxCategoryId('STANDARD'), '2026-12-05', false)->taxAmount);
    }

    public function test_two_rates_with_the_same_effective_date_are_rejected_by_the_database(): void
    {
        $this->standardTaxRate('VAT', '18.0000', '2026-01-01');

        $this->expectException(QueryException::class);
        $this->standardTaxRate('VAT', '18.0000', '2026-01-01');
    }
}
