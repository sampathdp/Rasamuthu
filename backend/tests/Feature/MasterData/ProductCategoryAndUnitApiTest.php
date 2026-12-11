<?php

namespace Tests\Feature\MasterData;

use App\Modules\Products\Models\ProductCategory;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class ProductCategoryAndUnitApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_seeded_reference_rows_received_public_ids(): void
    {
        foreach (['units_of_measure', 'tax_categories', 'payment_terms', 'price_lists'] as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('ulid')->count(), $table);
            $this->assertGreaterThan(0, DB::table($table)->count(), $table);
        }
    }

    public function test_categories_support_parent_child_hierarchy_and_reject_cycles(): void
    {
        $this->actingWithPermissions(['master_data.products.view', 'master_data.categories.manage']);

        $parent = $this->postJson('/api/v1/master-data/product-categories', ['code' => 'SPICES', 'name' => 'Spices', 'description' => 'Ground spices'])
            ->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $child = $this->postJson('/api/v1/master-data/product-categories', ['code' => 'CHILLI', 'name' => 'Chilli', 'parent_id' => $parent])
            ->assertCreated()->assertJsonPath('data.parent.code', 'SPICES')->json('data.id');

        $this->patchJson("/api/v1/master-data/product-categories/{$parent}", ['parent_id' => $child])
            ->assertStatus(422)->assertJsonPath('error.code', 'CATEGORY_HIERARCHY_CYCLE');
        $this->patchJson("/api/v1/master-data/product-categories/{$parent}", ['parent_id' => $parent])
            ->assertStatus(422)->assertJsonPath('error.code', 'CATEGORY_HIERARCHY_CYCLE');

        $this->getJson("/api/v1/master-data/product-categories?parent_id={$parent}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'CHILLI');
        $this->getJson('/api/v1/master-data/product-categories?root_only=1&search=spi')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson('/api/v1/master-data/product-categories', ['code' => 'SPICES', 'name' => 'Again'])
            ->assertStatus(422)->assertJsonValidationErrors(['code'], 'error.details');
        $this->assertAudited('product_category_created');
    }

    public function test_category_accounts_require_the_accounting_permission(): void
    {
        $this->actingWithPermissions(['master_data.categories.manage']);
        $account = DB::table('accounts')->where('code', '1300')->value('ulid');

        $this->postJson('/api/v1/master-data/product-categories', ['code' => 'FG', 'name' => 'Finished', 'inventory_account_id' => $account])
            ->assertForbidden();

        $this->actingWithPermissions(['master_data.categories.manage', 'accounting.accounts.manage']);
        $this->postJson('/api/v1/master-data/product-categories', ['code' => 'FG', 'name' => 'Finished', 'inventory_account_id' => $account])
            ->assertCreated()->assertJsonPath('data.inventory_account.code', '1300');
    }

    public function test_categories_in_use_cannot_be_archived(): void
    {
        $this->actingWithPermissions(['master_data.categories.manage']);
        $used = $this->category();
        $this->product(attributes: ['product_category_id' => $used->id]);
        $parent = $this->category();
        $this->category(['parent_id' => $parent->id]);
        $unused = $this->category();

        $this->deleteJson("/api/v1/master-data/product-categories/{$used->ulid}")->assertStatus(409)->assertJsonPath('error.code', 'RECORD_IN_USE');
        $this->deleteJson("/api/v1/master-data/product-categories/{$parent->ulid}")->assertStatus(409)
            ->assertJsonPath('error.details.used_in', ['product_categories']);
        $this->deleteJson("/api/v1/master-data/product-categories/{$unused->ulid}")->assertOk();
        $this->assertSoftDeleted('product_categories', ['id' => $unused->id]);

        $this->postJson("/api/v1/master-data/product-categories/{$used->ulid}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertFalse(ProductCategory::query()->findOrFail($used->id)->is_active);
    }

    public function test_units_can_be_created_and_deleted_while_unused(): void
    {
        $this->actingWithPermissions(['master_data.products.view', 'master_data.units.manage']);

        $id = $this->postJson('/api/v1/master-data/units-of-measure', [
            'code' => 'MG', 'name' => 'Milligram', 'uom_category' => 'mass', 'ratio_to_category_base' => '0.000001', 'decimal_places' => 0,
        ])->assertCreated()->assertJsonPath('data.ratio_to_category_base', '0.00000100')->json('data.id');

        $this->getJson('/api/v1/master-data/units-of-measure?uom_category=mass&sort=code')->assertOk()->assertJsonCount(3, 'data');
        $this->patchJson("/api/v1/master-data/units-of-measure/{$id}", ['ratio_to_category_base' => '0.00001'])->assertOk();
        $this->deleteJson("/api/v1/master-data/units-of-measure/{$id}")->assertOk();
        $this->assertDatabaseMissing('units_of_measure', ['code' => 'MG']);
        $this->assertAudited('unit_of_measure_deleted');
    }

    public function test_conversion_fields_of_units_in_use_are_locked(): void
    {
        $this->actingWithPermissions(['master_data.units.manage']);
        $this->product();
        $pkt = $this->publicId('units_of_measure', 'PKT');

        $this->patchJson("/api/v1/master-data/units-of-measure/{$pkt}", ['ratio_to_category_base' => '12'])
            ->assertStatus(409)->assertJsonPath('error.code', 'UNIT_IN_USE')->assertJsonPath('error.details.fields', ['ratio_to_category_base']);
        $this->patchJson("/api/v1/master-data/units-of-measure/{$pkt}", ['name' => 'Packet (sealed)', 'ratio_to_category_base' => '1'])
            ->assertOk()->assertJsonPath('data.name', 'Packet (sealed)');
        $this->deleteJson("/api/v1/master-data/units-of-measure/{$pkt}")->assertStatus(409)->assertJsonPath('error.code', 'RECORD_IN_USE');
    }

    public function test_a_category_has_one_base_unit_with_ratio_one(): void
    {
        $this->actingWithPermissions(['master_data.units.manage']);

        $this->postJson('/api/v1/master-data/units-of-measure', ['code' => 'T', 'name' => 'Tonne', 'uom_category' => 'mass', 'ratio_to_category_base' => '1', 'is_category_base' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'UNIT_CATEGORY_BASE_EXISTS');
        $this->postJson('/api/v1/master-data/units-of-measure', ['code' => 'DOZ', 'name' => 'Dozen', 'uom_category' => 'dozen', 'ratio_to_category_base' => '12', 'is_category_base' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'UNIT_BASE_RATIO_INVALID');
        $this->postJson('/api/v1/master-data/units-of-measure', ['code' => 'pkt', 'name' => 'Dup', 'uom_category' => 'count', 'ratio_to_category_base' => '1'])
            ->assertStatus(422)->assertJsonValidationErrors(['code'], 'error.details');
    }
}
