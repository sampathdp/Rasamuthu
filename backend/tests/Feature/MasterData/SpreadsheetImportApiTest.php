<?php

namespace Tests\Feature\MasterData;

use App\Modules\Customers\Models\Customer;
use App\Modules\Products\Models\Product;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SpreadsheetImportApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const CUSTOMERS = ['master_data.customers.view', 'master_data.customers.view_all', 'master_data.customers.create', 'master_data.customers.update'];

    private const PRODUCTS = ['master_data.products.view', 'master_data.products.create', 'master_data.products.update'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_customers_are_created_and_updated_by_code_with_header_names_normalized(): void
    {
        $this->actingWithPermissions(self::CUSTOMERS);
        $existing = $this->customer(['code' => 'C-OLD', 'name' => 'Old name']);

        $this->postJson('/api/v1/master-data/customers/import', ['rows' => [
            ['Code' => 'C-100', 'Name' => 'Lakmal Stores', 'Branch Code' => 'HO', 'Price List Code' => 'RETAIL', 'Phone' => 771234567,
                'Address Line1' => '12 Main Street', 'City' => 'Wellawaya', 'Contact Name' => 'Lakmal', 'Contact Mobile' => '0771234567'],
            ['code' => 'C-OLD', 'name' => 'New name', 'branch_code' => ''],
        ]])->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.updated', 1);

        $created = Customer::query()->where('code', 'C-100')->firstOrFail();
        $this->assertSame('771234567', $created->phone);
        $this->assertSame('RETAIL', $created->priceList?->code);
        $this->assertSame('Wellawaya', $created->addresses()->firstOrFail()->city);
        $this->assertSame('Lakmal', $created->contacts()->firstOrFail()->name);
        $this->assertFalse($created->is_credit_allowed);
        $this->assertSame('New name', $existing->refresh()->name);
        $this->assertAudited('customer_created', $created->id);
    }

    public function test_customer_import_is_all_or_nothing_and_reports_errors_per_row(): void
    {
        $this->actingWithPermissions(self::CUSTOMERS);

        $this->postJson('/api/v1/master-data/customers/import', ['rows' => [
            ['code' => 'C-OK', 'name' => 'Valid', 'branch_code' => 'HO'],
            ['code' => 'C-BAD', 'name' => 'Invalid', 'branch_code' => 'NOPE', 'email' => 'not-an-email'],
            ['code' => 'C-NONAME', 'branch_code' => 'HO'],
        ]])->assertStatus(422)
            ->assertJsonPath('error.code', 'IMPORT_FAILED')
            ->assertJsonCount(2, 'error.details.rows')
            ->assertJsonPath('error.details.rows.0.row', 3)
            ->assertJsonCount(2, 'error.details.rows.0.errors')
            ->assertJsonPath('error.details.rows.1.row', 4);

        $this->assertDatabaseMissing('customers', ['code' => 'C-OK']);
    }

    public function test_customer_import_needs_update_permission_for_existing_codes_and_full_visibility(): void
    {
        $this->customer(['code' => 'C-EXISTS']);
        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all', 'master_data.customers.create']);

        $this->postJson('/api/v1/master-data/customers/import', ['rows' => [['code' => 'C-EXISTS', 'name' => 'Renamed']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'IMPORT_FAILED');

        $this->actingWithPermissions(['master_data.customers.view']);
        $this->postJson('/api/v1/master-data/customers/import', ['rows' => [['code' => 'C-1', 'name' => 'X', 'branch_code' => 'HO']]])
            ->assertForbidden();
    }

    public function test_products_are_created_and_updated_by_code_with_labels_and_yes_no_flags(): void
    {
        $this->actingWithPermissions(self::PRODUCTS);
        $category = $this->category(['code' => 'SPICES']);

        $this->postJson('/api/v1/master-data/products/import', ['rows' => [
            ['Code' => 'FG-CHILLI-100', 'Name' => 'Chilli powder 100g', 'Category Code' => 'SPICES', 'Product Type' => 'Finished good',
                'Base Unit Code' => 'PKT', 'Barcode' => 4790000000017, 'Is Batch Tracked' => 'Yes', 'Standard Cost' => '85.5', 'Reorder Level' => 20],
        ]])->assertOk()->assertJsonPath('data.created', 1);

        $product = Product::query()->where('code', 'FG-CHILLI-100')->firstOrFail();
        $this->assertSame($category->id, (int) $product->product_category_id);
        $this->assertSame('4790000000017', $product->barcode);
        $this->assertTrue($product->is_batch_tracked);
        $this->assertSame('85.500000', $product->standard_cost);

        $this->postJson('/api/v1/master-data/products/import', ['rows' => [
            ['code' => 'FG-CHILLI-100', 'name' => 'Chilli powder 100 g', 'standard_cost' => '90'],
        ]])->assertOk()->assertJsonPath('data.updated', 1);

        $this->assertSame('Chilli powder 100 g', $product->refresh()->name);
        $this->assertSame('PKT', $product->baseUnit?->code);
    }

    public function test_product_import_rejects_unknown_references_and_duplicate_barcodes(): void
    {
        $this->actingWithPermissions(self::PRODUCTS);
        $this->category(['code' => 'SPICES']);
        $base = ['category_code' => 'SPICES', 'product_type' => 'finished_good', 'base_unit_code' => 'PKT'];

        $this->postJson('/api/v1/master-data/products/import', ['rows' => [
            ['code' => 'P-1', 'name' => 'One', 'barcode' => '111'] + $base,
            ['code' => 'P-2', 'name' => 'Two', 'barcode' => '111'] + $base,
            ['code' => 'P-3', 'name' => 'Three', 'base_unit_code' => 'LITRE-X', 'product_type' => 'gadget'] + $base,
        ]])->assertStatus(422)
            ->assertJsonPath('error.code', 'IMPORT_FAILED')
            ->assertJsonPath('error.details.rows.0.row', 3)
            ->assertJsonPath('error.details.rows.1.row', 4);

        $this->assertDatabaseMissing('products', ['code' => 'P-1']);
    }

    public function test_import_requires_create_permission_and_rows(): void
    {
        $this->actingWithPermissions(['master_data.products.view']);
        $this->postJson('/api/v1/master-data/products/import', ['rows' => [['code' => 'X']]])->assertForbidden();

        $this->actingWithPermissions(self::PRODUCTS);
        $this->postJson('/api/v1/master-data/products/import', ['rows' => []])
            ->assertStatus(422)->assertJsonValidationErrors(['rows'], 'error.details');
    }
}
