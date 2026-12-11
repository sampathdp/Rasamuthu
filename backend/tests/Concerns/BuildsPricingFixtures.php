<?php

namespace Tests\Concerns;

use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Requires BuildsErpFixtures. Price lists, price records and tax rates for Phase 2.2 tests.
 * Amounts and rates are SYNTHETIC TEST FIXTURES, never business defaults or statements of law.
 */
trait BuildsPricingFixtures
{
    protected function retailList(): PriceList
    {
        return PriceList::query()->where('code', 'RETAIL')->firstOrFail();
    }

    protected function priceList(string $code, array $attributes = []): PriceList
    {
        return PriceList::query()->create($attributes + [
            'code' => $code, 'name' => "List {$code}", 'currency_code' => 'LKR',
            'prices_include_tax' => false, 'is_default' => false, 'is_active' => true,
        ]);
    }

    /**
     * A product with base unit and NO price record (unlike BuildsErpFixtures::product()).
     */
    protected function unpricedProduct(array $attributes = []): Product
    {
        $product = Product::factory()->create($attributes);
        DB::table('product_units')->insert([
            'product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'factor_to_base' => 1,
            'is_sales_unit' => true, 'is_purchase_unit' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }

    protected function priceRecord(Product $product, PriceList $list, string $price, string $from, ?string $to = null, array $attributes = []): ProductPrice
    {
        return ProductPrice::query()->create($attributes + [
            'price_list_id' => $list->id, 'product_id' => $product->id, 'unit_id' => $product->base_unit_id,
            'price' => $price, 'minimum_price' => '0', 'effective_from' => $from, 'effective_to' => $to, 'is_active' => true,
        ]);
    }

    /**
     * SYNTHETIC TEST FIXTURE: a tax rate row (pending unless $approved), for any category.
     */
    protected function syntheticTaxRate(string $typeCode, string $categoryCode, string $rate, string $from, ?string $to = null, bool $approved = true, ?int $createdBy = null): int
    {
        return (int) DB::table('tax_rates')->insertGetId([
            'ulid' => (string) Str::ulid(),
            'tax_type_id' => DB::table('tax_types')->where('code', $typeCode)->value('id'),
            'tax_category_id' => DB::table('tax_categories')->where('code', $categoryCode)->value('id'),
            'rate' => $rate, 'effective_from' => $from, 'effective_to' => $to,
            'approved_at' => $approved ? now() : null,
            'created_by' => $createdBy,
            'notes' => 'SYNTHETIC TEST FIXTURE',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function ulidOf(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('ulid');
    }
}
