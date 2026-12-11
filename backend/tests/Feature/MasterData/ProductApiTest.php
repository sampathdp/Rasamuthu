<?php

namespace Tests\Feature\MasterData;

use App\Modules\Products\Models\Product;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class ProductApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const MANAGE = ['master_data.products.view', 'master_data.products.create', 'master_data.products.update', 'master_data.products.deactivate'];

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
        return $overrides + [
            'code' => 'FG-CHILLI-100',
            'barcode' => '4790000000017',
            'name' => 'Chilli powder 100g',
            'category_id' => $this->category()->ulid,
            'product_type' => 'finished_good',
            'base_unit_id' => $this->publicId('units_of_measure', 'PKT'),
            'tax_category_id' => $this->publicId('tax_categories', 'STANDARD'),
            'net_weight_grams' => '100',
        ];
    }

    public function test_product_is_created_with_ulid_references_and_no_internal_ids_are_exposed(): void
    {
        $user = $this->actingWithPermissions(self::MANAGE);

        $response = $this->postJson('/api/v1/master-data/products', $this->payload([
            'category_id' => $this->category(['code' => 'SPICES'])->ulid,
            'sales_unit_id' => $this->publicId('units_of_measure', 'BOX'),
            'units' => [['unit_id' => $this->publicId('units_of_measure', 'BOX'), 'factor_to_base' => '24', 'barcode' => '4790000000024']],
        ]))->assertCreated()
            ->assertJsonPath('data.code', 'FG-CHILLI-100')
            ->assertJsonPath('data.category.code', 'SPICES')
            ->assertJsonPath('data.base_unit.code', 'PKT')
            ->assertJsonPath('data.sales_unit.code', 'BOX')
            ->assertJsonPath('data.units.0.factor_to_base', '24.00000000')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.valuation_method', 'weighted_average')
            ->assertJsonMissingPath('data.product_category_id')
            ->assertJsonMissingPath('data.base_unit_id');

        $product = Product::query()->where('code', 'FG-CHILLI-100')->firstOrFail();
        $this->assertSame($product->ulid, $response->json('data.id'));
        $this->assertSame(26, strlen((string) $response->json('data.category.id')));
        $this->assertSame($user->id, (int) $product->created_by);
        $this->assertSame((int) $user->id, (int) $this->assertAudited('product_created', $product->id)->user_id);
    }

    public function test_validation_errors_are_reported_per_field(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/master-data/products', ['code' => 'bad code!', 'product_type' => 'gadget', 'category_id' => '01JUNKNOWNUNKNOWNUNKNOWN00'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['code', 'name', 'product_type', 'category_id', 'base_unit_id'], 'error.details');
    }

    public function test_duplicate_codes_and_barcodes_are_rejected(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $existing = $this->product(attributes: ['code' => 'DUP-1', 'barcode' => '123']);

        $this->postJson('/api/v1/master-data/products', $this->payload(['code' => $existing->code, 'barcode' => '123']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code', 'barcode'], 'error.details');
    }

    public function test_inactive_or_unknown_references_are_rejected(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $inactive = $this->category(['is_active' => false]);

        $this->postJson('/api/v1/master-data/products', $this->payload(['category_id' => $inactive->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors(['category_id'], 'error.details');
        $this->postJson('/api/v1/master-data/products', $this->payload(['base_unit_id' => (string) $this->unitId('PKT')]))
            ->assertStatus(422)->assertJsonValidationErrors(['base_unit_id'], 'error.details');
    }

    public function test_sales_unit_must_convert_to_the_base_unit(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/master-data/products', $this->payload(['sales_unit_id' => $this->publicId('units_of_measure', 'KG')]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UNIT_NOT_CONVERTIBLE');
        $this->assertDatabaseMissing('products', ['code' => 'FG-CHILLI-100']);
    }

    public function test_base_unit_factor_must_be_one(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/master-data/products', $this->payload([
            'units' => [['unit_id' => $this->publicId('units_of_measure', 'PKT'), 'factor_to_base' => '2']],
        ]))->assertStatus(422)->assertJsonPath('error.code', 'BASE_UNIT_FACTOR_INVALID');
    }

    public function test_permissions_are_enforced_per_action(): void
    {
        $product = $this->product();
        $this->actingWithPermissions(['master_data.products.view']);

        $this->getJson('/api/v1/master-data/products')->assertOk();
        $this->postJson('/api/v1/master-data/products', $this->payload())->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['name' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/master-data/products/{$product->ulid}/deactivate")->assertForbidden();

        $this->actingWithPermissions(['master_data.customers.view']);
        $this->getJson('/api/v1/master-data/products')->assertForbidden();
    }

    public function test_list_supports_search_filters_sorting_and_pagination(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $spices = $this->category(['code' => 'SPICES']);
        $this->product(attributes: ['code' => 'A-CURRY', 'name' => 'Curry powder', 'product_category_id' => $spices->id]);
        $this->product(attributes: ['code' => 'B-CHILLI', 'name' => 'Chilli powder', 'product_category_id' => $spices->id, 'status' => 'inactive']);
        $this->product(attributes: ['code' => 'C-FOIL', 'name' => 'Foil roll', 'product_type' => 'packaging_material']);

        $this->getJson('/api/v1/master-data/products?search=powder&sort=-code')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'B-CHILLI')
            ->assertJsonPath('meta.total', 2);

        $this->getJson("/api/v1/master-data/products?category_id={$spices->ulid}&status=active")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'A-CURRY');
        $this->getJson('/api/v1/master-data/products?product_type=packaging_material')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'C-FOIL');

        $this->getJson('/api/v1/master-data/products?per_page=2&sort=code')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.per_page', 2)->assertJsonPath('meta.last_page', 2);

        $this->getJson('/api/v1/master-data/products?search=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/master-data/products?sort=id')->assertStatus(422)->assertJsonValidationErrors(['sort'], 'error.details');
        $this->getJson('/api/v1/master-data/products?per_page=1000')->assertStatus(422);
    }

    public function test_base_unit_and_tracking_are_locked_once_stock_has_moved_but_other_fields_are_not(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->product();
        $kg = $this->publicId('units_of_measure', 'PCS');

        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['base_unit_id' => $kg])->assertOk();
        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['base_unit_id' => $this->publicId('units_of_measure', 'PKT')])->assertOk();

        $this->receiveStock($product, $this->warehouse(), '10', '5.00');
        $movement = DB::table('stock_movements')->where('product_id', $product->id)->first();

        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['base_unit_id' => $kg])
            ->assertStatus(409)->assertJsonPath('error.code', 'PRODUCT_HAS_STOCK_HISTORY');
        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['is_stock_tracked' => false])
            ->assertStatus(409);

        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['name' => 'Renamed', 'standard_cost' => '7.5'])
            ->assertOk()->assertJsonPath('data.name', 'Renamed');

        $this->assertEquals($movement, DB::table('stock_movements')->where('product_id', $product->id)->first(), 'Historical stock movements must not change.');
        $audit = $this->assertAudited('product_updated', $product->id);
        $this->assertSame('Renamed', json_decode($audit->new_values, true)['name']);
    }

    public function test_deactivate_and_activate_are_audited(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->product();

        $this->postJson("/api/v1/master-data/products/{$product->ulid}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertAudited('product_deactivated', $product->id);
        $this->postJson("/api/v1/master-data/products/{$product->ulid}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertAudited('product_activated', $product->id);
    }

    public function test_unused_products_can_be_archived_but_used_products_cannot(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $unused = $this->product();
        $used = $this->product();
        $this->receiveStock($used, $this->warehouse(), '1', '1.00');

        $this->deleteJson("/api/v1/master-data/products/{$unused->ulid}")->assertOk()->assertJsonPath('data.archived', true);
        $this->assertSoftDeleted('products', ['id' => $unused->id]);
        $this->getJson("/api/v1/master-data/products/{$unused->ulid}")->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->assertAudited('product_archived', $unused->id);

        $this->deleteJson("/api/v1/master-data/products/{$used->ulid}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RECORD_IN_USE')
            ->assertJsonPath('error.details.used_in', fn (array $tables): bool => in_array('stock_movements', $tables, true));
        $this->assertNotSoftDeleted('products', ['id' => $used->id]);
    }

    public function test_alternative_units_are_replaced_and_audited(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->product();
        $box = $this->publicId('units_of_measure', 'BOX');

        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", [
            'units' => [['unit_id' => $box, 'factor_to_base' => '12', 'is_purchase_unit' => false]],
            'sales_unit_id' => $box,
        ])->assertOk()->assertJsonCount(1, 'data.units')->assertJsonPath('data.units.0.unit.code', 'BOX');

        $this->assertSame(1, DB::table('product_units')->where('product_id', $product->id)->count());
        $this->assertAudited('product_units_changed', $product->id);
    }
}
