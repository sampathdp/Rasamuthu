<?php

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\Accounting\Services\JournalPostingService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Year-end closing moves profit to retained earnings; opening balances load the starting ledger.
 */
class YearEndAndOpeningBalanceTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private FinancialYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->year = FinancialYear::query()->firstOrFail();
        $this->actingWithPermissions(['accounting.periods.manage', 'accounting.reports.view', 'accounting.journals.post']);
    }

    private function trade(): void
    {
        $journals = app(JournalPostingService::class);
        $journals->post(new JournalEntryData($this->branch->id, '2026-12-05', JournalSource::Tax, 'Sales', [
            JournalLineData::debit($this->accountId('1010'), '5000.00'), JournalLineData::credit($this->accountId('4010'), '5000.00'),
        ]));
        $journals->post(new JournalEntryData($this->branch->id, '2026-12-06', JournalSource::Tax, 'Fuel', [
            JournalLineData::debit($this->accountId('6010'), '1500.00'), JournalLineData::credit($this->accountId('1010'), '1500.00'),
        ]));
    }

    public function test_closing_a_year_moves_the_profit_to_retained_earnings_and_locks_the_year(): void
    {
        $this->trade();
        $this->getJson("/api/v1/accounting/financial-years/{$this->year->id}/closing-preview")->assertOk()->assertJsonPath('data.profit', '3500.00');

        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame('0.00', number_format((float) $this->ledgerBalance('4010'), 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $this->ledgerBalance('6010'), 2, '.', ''));
        $this->assertSame(-3500.0, (float) $this->ledgerBalance('3020'));
        $this->assertAllJournalsBalanced();

        $report = $this->getJson('/api/v1/accounting/reports/profit-and-loss?date_from=2026-04-01&date_to=2027-03-31')->assertOk();
        $report->assertJsonPath('data.net_profit', '3500.00');
        $this->getJson('/api/v1/accounting/reports/balance-sheet?as_of=2027-03-31')->assertOk()->assertJsonPath('data.is_balanced', true);

        $this->assertSame(0, DB::table('accounting_periods')->where('financial_year_id', $this->year->id)->where('status', 'open')->count());
        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/close")->assertStatus(409)->assertJsonPath('error.code', 'FINANCIAL_YEAR_CLOSED');
    }

    public function test_a_closed_year_can_be_reopened_with_a_reason_and_closed_again(): void
    {
        $this->trade();
        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/close")->assertOk();
        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/reopen", [])->assertStatus(422);
        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/reopen", ['reason' => 'Late invoice'])->assertOk()->assertJsonPath('data.status', 'open');

        $this->assertSame(0.0, (float) $this->ledgerBalance('3020'));
        $this->assertSame(-5000.0, (float) $this->ledgerBalance('4010'));
        $this->getJson('/api/v1/accounting/reports/profit-and-loss?date_from=2026-04-01&date_to=2027-03-31')->assertJsonPath('data.net_profit', '3500.00');

        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/close")->assertOk();
        $this->assertSame(-3500.0, (float) $this->ledgerBalance('3020'));
        $this->assertAllJournalsBalanced();
    }

    public function test_opening_balances_balance_to_equity_and_refuse_control_accounts(): void
    {
        $payload = [
            'branch_id' => DB::table('branches')->where('id', $this->branch->id)->value('ulid'),
            'as_of' => '2026-12-01',
            'lines' => [
                ['account_code' => '1010', 'debit' => '10000.00'],
                ['account_code' => '1510', 'debit' => '50000.00'],
                ['account_code' => '2510', 'credit' => '20000.00'],
            ],
        ];
        $this->postJson('/api/v1/accounting/opening-balances', $payload + ['validate_only' => true])->assertOk()
            ->assertJsonPath('data.balancing_to_equity', '40000.00')->assertJsonPath('data.journal_entry', null);
        $this->assertSame(0, DB::table('journal_entries')->where('journal_source', 'opening_balance')->count());

        $this->postJson('/api/v1/accounting/opening-balances', $payload)->assertCreated();
        $this->assertSame(10000.0, (float) $this->ledgerBalance('1010'));
        $this->assertSame(-40000.0, (float) $this->ledgerBalance('3030'));
        $this->assertAllJournalsBalanced();

        $payload['lines'][] = ['account_code' => '1300', 'debit' => '100.00'];
        $this->postJson('/api/v1/accounting/opening-balances', $payload)->assertStatus(422)->assertJsonPath('error.code', 'OPENING_BALANCE_INVALID');
    }

    public function test_year_closing_needs_permission(): void
    {
        $this->actingWithPermissions(['accounting.reports.view']);
        $this->postJson("/api/v1/accounting/financial-years/{$this->year->id}/close")->assertForbidden();
        $this->postJson('/api/v1/accounting/opening-balances', [])->assertForbidden();
    }
}
