<?php

namespace Tests\Feature\Sales;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * The expense screens: list, form options, approval by someone else, and reversal.
 */
class ExpenseWebTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MAKER = ['expenses.create', 'expenses.view', 'expenses.view_all'];

    private const CHECKER = ['expenses.view', 'expenses.view_all', 'expenses.approve', 'expenses.post'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    private function record(string $net = '1500.00', ?string $date = '2026-12-05'): string
    {
        return (string) $this->postJson('/api/v1/expenses', [
            'branch_id' => DB::table('branches')->where('id', $this->branch->id)->value('ulid'),
            'expense_category_id' => DB::table('expense_categories')->where('code', 'FUEL')->value('id'),
            'expense_date' => $date,
            'net_amount' => $net,
            'paid_from_account_id' => DB::table('cash_bank_accounts')->where('id', $this->cashAccountId())->value('ulid'),
            'description' => 'Diesel',
        ])->assertCreated()->json('data.id');
    }

    public function test_the_form_options_and_list_use_public_references(): void
    {
        $this->actingWithPermissions(self::MAKER);
        $options = $this->getJson('/api/v1/expenses/options')->assertOk();
        $this->assertNotEmpty($options->json('data.categories'));
        $this->assertNotEmpty($options->json('data.paid_from_accounts'));
        $this->assertNotEmpty($options->json('data.branches'));

        $id = $this->record();
        $list = $this->getJson('/api/v1/expenses')->assertOk()->assertJsonPath('data.0.id', $id);
        $list->assertJsonPath('data.0.status', 'submitted')->assertJsonPath('data.0.category.code', 'FUEL')->assertJsonPath('data.0.created_by_me', true);
        $this->getJson('/api/v1/expenses?status=posted')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/expenses?search=Diesel')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_person_who_recorded_an_expense_cannot_approve_it(): void
    {
        $this->actingWithPermissions([...self::MAKER, 'expenses.approve']);
        $id = $this->record();
        $this->postJson("/api/v1/expenses/{$id}/approve")->assertForbidden()->assertJsonPath('error.code', 'EXPENSE_SELF_APPROVAL');

        $this->actingWithPermissions(self::CHECKER);
        $this->postJson("/api/v1/expenses/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_a_posted_expense_can_be_reversed_once(): void
    {
        $this->actingWithPermissions(self::MAKER);
        $id = $this->record('2000.00');
        $this->actingWithPermissions(self::CHECKER);
        $this->postJson("/api/v1/expenses/{$id}/approve")->assertOk();
        $this->postJson("/api/v1/expenses/{$id}/post")->assertOk();
        $this->assertSame('2000.00', $this->ledgerBalance('6010'));

        $this->postJson("/api/v1/expenses/{$id}/reverse", ['reason' => 'Wrong amount'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('0.00', $this->ledgerBalance('6010'));
        $this->postJson("/api/v1/expenses/{$id}/reverse", ['reason' => 'Again'])->assertStatus(409);
        $this->assertAllJournalsBalanced();
    }

    public function test_a_rejected_expense_cannot_be_posted(): void
    {
        $this->actingWithPermissions(self::MAKER);
        $id = $this->record();
        $this->actingWithPermissions(self::CHECKER);
        $this->postJson("/api/v1/expenses/{$id}/reject", ['reason' => 'No receipt'])->assertOk()->assertJsonPath('data.rejection_reason', 'No receipt');
        $this->postJson("/api/v1/expenses/{$id}/post")->assertStatus(409);
    }

    public function test_listing_needs_permission(): void
    {
        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/expenses')->assertForbidden();
    }
}
