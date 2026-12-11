<?php

namespace Tests\Feature\MasterData;

use App\Modules\Suppliers\Models\Supplier;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SupplierApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const MANAGE = ['master_data.suppliers.view', 'master_data.suppliers.create', 'master_data.suppliers.update'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_supplier_crud_with_payment_terms_and_addresses(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $id = $this->postJson('/api/v1/master-data/suppliers', [
            'code' => 'S-001',
            'name' => 'Lanka Packaging',
            'payment_term_id' => $this->publicId('payment_terms', 'CR30'),
            'credit_days' => 30,
            'addresses' => [['address_type' => 'billing', 'line1' => 'Industrial Zone', 'is_default' => true]],
        ])->assertCreated()
            ->assertJsonPath('data.payment_term.code', 'CR30')
            ->assertJsonPath('data.credit_days', 30)
            ->assertJsonPath('data.status', 'active')
            ->json('data.id');

        $this->patchJson("/api/v1/master-data/suppliers/{$id}", ['name' => 'Lanka Packaging (Pvt) Ltd'])->assertOk();
        $this->getJson("/api/v1/master-data/suppliers/{$id}")->assertOk()->assertJsonPath('data.name', 'Lanka Packaging (Pvt) Ltd');
        $this->postJson("/api/v1/master-data/suppliers/{$id}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->getJson('/api/v1/master-data/suppliers?status=inactive&search=lanka')->assertOk()->assertJsonCount(1, 'data');

        $supplier = Supplier::query()->where('ulid', $id)->firstOrFail();
        $this->assertAudited('supplier_created', $supplier->id);
        $this->assertAudited('supplier_deactivated', $supplier->id);
    }

    public function test_bank_detail_changes_are_audited_with_the_account_number_masked(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $supplier = Supplier::factory()->create(['bank_account_number' => '000111222333']);

        $this->patchJson("/api/v1/master-data/suppliers/{$supplier->ulid}", ['bank_name' => 'People\'s Bank', 'bank_account_number' => '999888777666'])
            ->assertOk()->assertJsonPath('data.bank_account_number', '999888777666');

        $audit = $this->assertAudited('supplier_bank_details_changed', $supplier->id);
        $this->assertSame('********2333', json_decode($audit->old_values, true)['bank_account_number']);
        $this->assertSame('********7666', json_decode($audit->new_values, true)['bank_account_number']);
        $this->assertStringNotContainsString('999888777666', (string) $audit->new_values);
    }

    public function test_duplicate_code_negative_credit_days_and_missing_permission_are_rejected(): void
    {
        $existing = Supplier::factory()->create(['code' => 'S-DUP']);
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/master-data/suppliers', ['code' => 'S-DUP', 'name' => 'X', 'credit_days' => -5])
            ->assertStatus(422)->assertJsonValidationErrors(['code', 'credit_days'], 'error.details');

        $this->actingWithPermissions(['master_data.suppliers.view']);
        $this->postJson('/api/v1/master-data/suppliers', ['code' => 'S-2', 'name' => 'X'])->assertForbidden();
        $this->patchJson("/api/v1/master-data/suppliers/{$existing->ulid}", ['name' => 'X'])->assertForbidden();
    }
}
