<?php

namespace Tests\Feature\Tax;

use App\Modules\Tax\Models\TaxType;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Tax types, categories and rates here are SYNTHETIC TEST FIXTURES.
 */
class TaxConfigurationApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * @return array<string, mixed>
     */
    private function type(array $overrides = []): array
    {
        return $overrides + ['code' => 'TEST_TAX', 'name' => 'Synthetic tax', 'applies_to' => 'both', 'is_recoverable' => true, 'calculation_order' => 5, 'is_compound' => false];
    }

    public function test_seeded_tax_types_are_listed_without_rates(): void
    {
        $this->actingWithPermissions(['tax.view']);

        $this->getJson('/api/v1/tax/types')->assertOk()
            ->assertJsonPath('data.0.code', 'SSCL')
            ->assertJsonPath('data.1.code', 'VAT')
            ->assertJsonPath('data.1.output_account.code', '2100')
            ->assertJsonMissingPath('data.0.output_account_id');
        $this->assertSame(0, DB::table('tax_rates')->count(), 'No tax rate is ever seeded.');
    }

    public function test_tax_type_accounts_need_accounting_permission(): void
    {
        $this->actingWithPermissions(['tax.view', 'tax.manage']);
        $this->postJson('/api/v1/tax/types', $this->type(['output_account_id' => $this->publicId('accounts', '2100')]))->assertForbidden();
        $id = $this->postJson('/api/v1/tax/types', $this->type())->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $this->assertAudited('tax_type_created');

        $this->actingWithPermissions(['tax.view', 'tax.manage', 'accounting.accounts.manage']);
        $this->patchJson("/api/v1/tax/types/{$id}", ['output_account_id' => $this->publicId('accounts', '2100')])
            ->assertOk()->assertJsonPath('data.output_account.code', '2100');
    }

    public function test_calculation_settings_lock_once_documents_used_the_type_and_drafts_block_deactivation(): void
    {
        $this->standardTaxRate('VAT', '10.0000', '2026-01-01');
        $product = $this->product('100.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $this->draftInvoice($this->customer(), $this->warehouse(), [['product' => $product, 'quantity' => '1']], 'cash');
        $vat = TaxType::query()->where('code', 'VAT')->firstOrFail();
        $this->actingWithPermissions(['tax.view', 'tax.manage']);

        $this->patchJson("/api/v1/tax/types/{$vat->ulid}", ['is_compound' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'TAX_TYPE_IN_USE')->assertJsonPath('error.details.fields.0', 'is_compound');
        $this->patchJson("/api/v1/tax/types/{$vat->ulid}", ['name' => 'Value Added Tax (renamed)'])->assertOk();
        $this->postJson("/api/v1/tax/types/{$vat->ulid}/deactivate")->assertStatus(409)->assertJsonPath('error.code', 'TAX_TYPE_USED_BY_DRAFTS');
    }

    public function test_tax_categories_are_maintained_and_their_code_locks_once_used(): void
    {
        $this->actingWithPermissions(['tax.view', 'tax.manage']);
        $id = $this->postJson('/api/v1/tax/categories', ['code' => 'TEST_REDUCED', 'name' => 'Synthetic reduced', 'requires_tax_rate' => true])
            ->assertCreated()->assertJsonPath('data.requires_tax_rate', true)->json('data.id');

        $this->patchJson("/api/v1/tax/categories/{$id}", ['code' => 'TEST_REDUCED_2'])->assertOk();
        $this->unpricedProduct(['tax_category_id' => DB::table('tax_categories')->where('ulid', $id)->value('id')]);
        $this->patchJson("/api/v1/tax/categories/{$id}", ['code' => 'TEST_REDUCED_3'])
            ->assertStatus(409)->assertJsonPath('error.code', 'TAX_CATEGORY_IN_USE');
        $this->postJson("/api/v1/tax/categories/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertAudited('tax_category_deactivated');

        $this->getJson('/api/v1/tax/categories?requires_tax_rate=1')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_tax_view_cannot_change_configuration(): void
    {
        $this->actingWithPermissions(['tax.view']);
        $vat = TaxType::query()->where('code', 'VAT')->firstOrFail();

        $this->postJson('/api/v1/tax/types', $this->type())->assertForbidden();
        $this->patchJson("/api/v1/tax/types/{$vat->ulid}", ['is_compound' => true])->assertForbidden();
        $this->postJson('/api/v1/tax/categories', ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->assertFalse($vat->refresh()->is_compound);
    }
}
