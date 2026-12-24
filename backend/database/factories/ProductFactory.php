<?php

namespace Database\Factories;

use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Requires ReferenceDataSeeder (units of measure) to have run.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'code' => 'P'.Str::upper(Str::random(8)),
            'name' => 'Test product '.fake()->words(2, true),
            'product_category_id' => fn (): int => $this->defaultCategoryId(),
            'product_type' => ProductType::FinishedGood,
            'base_unit_id' => fn (): int => (int) DB::table('units_of_measure')->where('code', 'PKT')->value('id'),
            'is_stock_tracked' => true,
            'is_batch_tracked' => false,
            'is_sellable' => true,
            'is_purchasable' => true,
            'reorder_level' => '0',
            'reorder_quantity' => '0',
            'negative_stock_limit' => '0',
            'standard_cost' => '0',
            'status' => 'active',
        ];
    }

    private function defaultCategoryId(): int
    {
        $id = DB::table('product_categories')->where('code', 'TEST')->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('product_categories')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'TEST', 'name' => 'Test products', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
