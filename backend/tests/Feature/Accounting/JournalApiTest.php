<?php

namespace Tests\Feature\Accounting;

use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class JournalApiTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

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
            'branch_id' => $this->branch->id,
            'entry_date' => '2026-12-05',
            'narration' => 'Owner capital introduced',
            'lines' => [
                ['account_code' => '1100', 'debit' => '500000.00'],
                ['account_code' => '3010', 'credit' => '500000.00'],
            ],
        ];
    }

    public function test_accountant_can_create_draft_post_and_reverse_through_the_api(): void
    {
        $this->actingWithPermissions(['accounting.journals.create', 'accounting.journals.post', 'accounting.journals.reverse', 'accounting.journals.view']);

        $draft = $this->postJson('/api/v1/accounting/journal-entries', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');

        $id = $draft->json('data.id');
        $this->postJson("/api/v1/accounting/journal-entries/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted');

        $this->postJson("/api/v1/accounting/journal-entries/{$id}/reverse", ['reason' => 'Wrong account'])
            ->assertCreated()
            ->assertJsonPath('data.reversal_of', $draft->json('data.entry_number'));

        $this->getJson("/api/v1/accounting/journal-entries/{$id}")->assertOk()->assertJsonPath('data.status', 'reversed');
    }

    public function test_creating_with_post_flag_requires_post_permission(): void
    {
        $this->actingWithPermissions(['accounting.journals.create']);

        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(['post' => true]))->assertForbidden();
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload())->assertCreated();
    }

    public function test_validation_errors_use_the_standard_envelope(): void
    {
        $this->actingWithPermissions(['accounting.journals.create']);

        $this->postJson('/api/v1/accounting/journal-entries', ['lines' => [['account_code' => 'NOPE', 'debit' => '1.234']]])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['message', 'error' => ['code', 'details' => ['branch_id', 'entry_date', 'narration', 'lines', 'lines.0.account_code', 'lines.0.debit']], 'request_id']);
    }

    public function test_business_rule_violations_return_422_with_a_machine_readable_code(): void
    {
        $this->actingWithPermissions(['accounting.journals.create', 'accounting.journals.post']);

        $this->postJson('/api/v1/accounting/journal-entries', $this->payload([
            'post' => true,
            'lines' => [['account_code' => '1100', 'debit' => '10.00'], ['account_code' => '3010', 'credit' => '9.00']],
        ]))->assertStatus(422)->assertJsonPath('error.code', 'JOURNAL_NOT_BALANCED');
    }

    public function test_financial_reports_balance_after_postings(): void
    {
        $this->actingWithPermissions(['accounting.journals.create', 'accounting.journals.post', 'accounting.reports.view']);

        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(['post' => true]))->assertCreated();
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload([
            'post' => true,
            'narration' => 'Rent paid',
            'lines' => [['account_code' => '6520', 'debit' => '45000.00'], ['account_code' => '1100', 'credit' => '45000.00']],
        ]))->assertCreated();

        $this->getJson('/api/v1/accounting/reports/trial-balance?date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.totals.closing_debit', '500000.00')
            ->assertJsonPath('data.totals.closing_credit', '500000.00');

        $this->getJson('/api/v1/accounting/reports/profit-and-loss?date_from=2026-04-01&date_to=2027-03-31')
            ->assertOk()
            ->assertJsonPath('data.net_profit', '-45000.00');

        $this->getJson('/api/v1/accounting/reports/balance-sheet?as_of=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.assets.total', '455000.00')
            ->assertJsonPath('data.unappropriated_earnings', '-45000.00');

        $ledger = $this->getJson('/api/v1/accounting/reports/general-ledger?account_code=1100&date_from=2026-12-01&date_to=2026-12-31')->assertOk();
        $this->assertSame('455000.00', collect($ledger->json('data.lines'))->last()['running_balance']);
    }
}
