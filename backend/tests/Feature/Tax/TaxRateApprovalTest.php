<?php

namespace Tests\Feature\Tax;

use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Tax\Models\TaxRate;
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
 * Every rate in this file is a SYNTHETIC TEST FIXTURE used to exercise the maker-checker and
 * effective-dating controls. None is a statement about Sri Lankan tax law.
 */
class TaxRateApprovalTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsPricingFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MAKER = ['tax.view', 'tax.manage'];

    private const CHECKER = ['tax.view', 'tax.rates.approve'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * @return array<string, mixed>
     */
    private function rate(array $overrides = []): array
    {
        return $overrides + [
            'tax_type_id' => $this->publicId('tax_types', 'VAT'),
            'tax_category_id' => $this->publicId('tax_categories', 'STANDARD'),
            'rate' => '12.5',
            'effective_from' => '2027-01-01',
            'legal_reference' => 'SYNTHETIC TEST FIXTURE',
        ];
    }

    private function enter(array $overrides = []): string
    {
        $this->actingWithPermissions(self::MAKER);

        return (string) $this->postJson('/api/v1/tax/rates', $this->rate($overrides))->assertCreated()->json('data.id');
    }

    private function approve(string $rateId): TestResponse
    {
        $this->actingWithPermissions(self::CHECKER);

        return $this->postJson("/api/v1/tax/rates/{$rateId}/approve");
    }

    private function vatOn(string $date): string
    {
        $calculator = app(TaxCalculator::class);
        $calculator->flushCache();

        return $calculator->calculate('1000.00', $this->taxCategoryId('STANDARD'), $date, false)->taxAmount;
    }

    public function test_entered_rate_is_pending_and_never_used_until_another_user_approves_it(): void
    {
        $maker = $this->actingWithPermissions([...self::MAKER, 'tax.rates.approve']);
        $id = $this->postJson('/api/v1/tax/rates', $this->rate())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.rate', '12.5000')
            ->assertJsonPath('data.tax_type.code', 'VAT')
            ->assertJsonPath('data.entered_by.id', $maker->ulid)
            ->json('data.id');
        $this->assertSame('0.00', $this->vatOn('2027-01-05'), 'A pending rate must not affect calculations.');

        $this->postJson("/api/v1/tax/rates/{$id}/approve")->assertStatus(403)->assertJsonPath('error.code', 'TAX_RATE_SELF_APPROVAL');

        $checker = $this->actingWithPermissions(self::CHECKER);
        $this->postJson("/api/v1/tax/rates/{$id}/approve")
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approved_by.id', $checker->ulid);
        $this->postJson("/api/v1/tax/rates/{$id}/approve")->assertStatus(409)->assertJsonPath('error.code', 'TAX_RATE_ALREADY_APPROVED');

        $this->assertSame('125.00', $this->vatOn('2027-01-05'));
        $this->assertSame('0.00', $this->vatOn('2026-12-31'));
        $rateId = (int) TaxRate::query()->where('ulid', $id)->value('id');
        $this->assertAudited('tax_rate_created', $rateId);
        $this->assertAudited('tax_rate_approved', $rateId);
    }

    public function test_independent_approval_can_be_switched_off_by_configuration(): void
    {
        config(['erp.tax.require_independent_approval' => false]);
        $this->actingWithPermissions([...self::MAKER, 'tax.rates.approve']);
        $id = $this->postJson('/api/v1/tax/rates', $this->rate())->assertCreated()->json('data.id');

        $this->postJson("/api/v1/tax/rates/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_unauthorised_users_cannot_enter_or_approve_rates(): void
    {
        $this->actingWithPermissions(['tax.view']);
        $this->postJson('/api/v1/tax/rates', $this->rate())->assertForbidden();
        $this->getJson('/api/v1/tax/rates')->assertOk();

        $id = $this->enter();
        $this->postJson("/api/v1/tax/rates/{$id}/approve")->assertForbidden();

        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/tax/rates')->assertForbidden();
        $this->assertSame(0, DB::table('tax_rates')->whereNotNull('approved_at')->count());
    }

    public function test_overlapping_periods_are_rejected(): void
    {
        $first = $this->enter(['effective_from' => '2027-01-01', 'effective_to' => '2027-06-30']);

        $this->postJson('/api/v1/tax/rates', $this->rate(['effective_from' => '2027-06-01']))
            ->assertStatus(409)->assertJsonPath('error.code', 'TAX_RATE_PERIOD_OVERLAP')
            ->assertJsonPath('error.details.conflicting_rates.0.id', $first)
            ->assertJsonPath('error.details.conflicting_rates.0.status', 'pending');
        $this->postJson('/api/v1/tax/rates', $this->rate(['effective_from' => '2027-07-01']))->assertCreated();
        $this->postJson('/api/v1/tax/rates', $this->rate(['tax_type_id' => $this->publicId('tax_types', 'SSCL'), 'effective_from' => '2027-06-01']))
            ->assertCreated();
    }

    public function test_supersede_ends_the_approved_rate_only_when_the_new_rate_is_approved(): void
    {
        $old = $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');

        $this->actingWithPermissions(self::MAKER);
        $this->postJson('/api/v1/tax/rates', $this->rate(['effective_from' => '2027-01-01']))->assertStatus(409);
        $new = $this->postJson('/api/v1/tax/rates', $this->rate(['effective_from' => '2027-01-01', 'supersede' => true]))->assertCreated()->json('data.id');

        $this->assertNull(TaxRate::query()->findOrFail($old)->effective_to, 'Entering the new rate must not touch the approved one.');
        $this->assertSame('100.00', $this->vatOn('2027-02-01'), 'Until approval the old approved rate still applies.');

        $this->approve($new)->assertOk();

        $this->assertSame('2026-12-31', TaxRate::query()->findOrFail($old)->effective_to?->toDateString());
        $this->assertSame('100.00', $this->vatOn('2026-12-31'));
        $this->assertSame('125.00', $this->vatOn('2027-01-01'));
        $this->assertAudited('tax_rate_superseded', $old);
    }

    public function test_rates_cannot_be_backdated_over_existing_documents(): void
    {
        $product = $this->product('100.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $this->draftInvoice($this->customer(), $this->warehouse(), [['product' => $product, 'quantity' => '1']], 'cash');

        $this->actingWithPermissions(self::MAKER);
        $this->postJson('/api/v1/tax/rates', $this->rate(['effective_from' => '2026-12-01']))
            ->assertStatus(409)->assertJsonPath('error.code', 'TAX_PERIOD_HAS_DOCUMENTS')->assertJsonPath('error.details.sales_invoices', 1);
        $this->postJson('/api/v1/tax/rates', $this->rate(['effective_from' => '2026-12-06']))->assertCreated();
    }

    public function test_approved_rate_keeps_its_rate_and_start_and_can_only_end_after_its_last_use(): void
    {
        $id = $this->syntheticTaxRate('VAT', 'STANDARD', '10.0000', '2026-01-01');
        $ulid = $this->ulidOf('tax_rates', $id);
        $product = $this->product('100.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '5', '40');
        app(SalesInvoiceService::class)->post($this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '1']], 'cash'));

        $this->actingWithPermissions(self::MAKER);
        $this->patchJson("/api/v1/tax/rates/{$ulid}", ['rate' => '11'])->assertStatus(409)->assertJsonPath('error.code', 'TAX_RATE_APPROVED');
        $this->patchJson("/api/v1/tax/rates/{$ulid}", ['effective_to' => '2026-12-31'])->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->patchJson("/api/v1/tax/rates/{$ulid}", ['legal_reference' => 'SYNTHETIC REF 2'])->assertOk();
        $this->deleteJson("/api/v1/tax/rates/{$ulid}")->assertStatus(409)->assertJsonPath('error.code', 'TAX_RATE_APPROVED');

        $this->actingWithPermissions([...self::MAKER, 'tax.rates.approve']);
        $this->patchJson("/api/v1/tax/rates/{$ulid}", ['effective_to' => '2026-12-04'])->assertStatus(409)->assertJsonPath('error.code', 'TAX_RATE_IN_USE');
        $this->patchJson("/api/v1/tax/rates/{$ulid}", ['effective_to' => '2026-12-31'])->assertOk()->assertJsonPath('data.effective_to', '2026-12-31');
        $this->assertSame('10.0000', (string) TaxRate::query()->findOrFail($id)->rate);
    }

    public function test_pending_rates_can_be_corrected_or_deleted(): void
    {
        $id = $this->enter();
        $this->patchJson("/api/v1/tax/rates/{$id}", ['rate' => '13', 'effective_to' => '2027-12-31'])->assertOk()->assertJsonPath('data.rate', '13.0000');
        $this->deleteJson("/api/v1/tax/rates/{$id}")->assertOk();

        $this->assertDatabaseMissing('tax_rates', ['ulid' => $id]);
        $this->assertAudited('tax_rate_deleted');
    }

    public function test_approval_requires_the_posting_accounts_of_the_tax_type(): void
    {
        $this->actingWithPermissions(['tax.view', 'tax.manage']);
        $this->postJson('/api/v1/tax/types', [
            'code' => 'TEST_LEVY', 'name' => 'Synthetic levy', 'applies_to' => 'sales', 'is_recoverable' => false, 'calculation_order' => 3, 'is_compound' => false,
        ])->assertCreated();
        $id = $this->enter(['tax_type_id' => $this->publicId('tax_types', 'TEST_LEVY')]);

        $this->approve($id)->assertStatus(422)->assertJsonPath('error.code', 'TAX_ACCOUNT_MISSING')->assertJsonPath('error.details.missing.0', 'output_account');
    }
}
