<?php

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Enums\JournalStatus;
use App\Modules\Accounting\Models\AccountingPeriod;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\AccountingPeriodService;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class JournalPostingTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private JournalPostingService $posting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->posting = app(JournalPostingService::class);
    }

    /**
     * @param  list<JournalLineData>  $lines
     */
    private function entry(array $lines, string $date = '2026-12-05', JournalSource $source = JournalSource::Manual, ?string $sourceType = null, ?int $sourceId = null, ?string $event = null): JournalEntryData
    {
        return new JournalEntryData($this->branch->id, $date, $source, 'Test entry', $lines, $sourceType, $sourceId, $event);
    }

    private function rentPayment(string $amount = '25000.00'): JournalEntryData
    {
        return $this->entry([
            JournalLineData::debit($this->accountId('6520'), $amount),
            JournalLineData::credit($this->accountId('1100'), $amount),
        ]);
    }

    public function test_balanced_entry_is_posted_with_a_sequential_number_and_totals(): void
    {
        $entry = $this->posting->post($this->rentPayment());

        $this->assertSame(JournalStatus::Posted, $entry->status);
        $this->assertSame('JE-2026-000001', $entry->entry_number);
        $this->assertSame('25000.00', (string) $entry->total_debit);
        $this->assertSame('25000.00', (string) $entry->total_credit);
        $this->assertSame(2, $entry->lines()->count());
        $this->assertNotNull($entry->accounting_period_id);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal_posted', 'auditable_id' => $entry->id]);

        $this->assertSame('JE-2026-000002', $this->posting->post($this->rentPayment('10.00'))->entry_number);
    }

    public function test_unbalanced_entry_is_rejected_and_nothing_is_written(): void
    {
        try {
            $this->posting->post($this->entry([
                JournalLineData::debit($this->accountId('6520'), '100.00'),
                JournalLineData::credit($this->accountId('1100'), '99.99'),
            ]));
            $this->fail('Unbalanced entry was accepted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('JOURNAL_NOT_BALANCED', $exception->errorCode);
        }

        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_invalid_lines_are_rejected(): void
    {
        $cases = [
            'JOURNAL_TOO_FEW_LINES' => [JournalLineData::debit($this->accountId('6520'), '1.00')],
            'JOURNAL_INVALID_PRECISION' => [new JournalLineData($this->accountId('6520'), '1.005'), new JournalLineData($this->accountId('1100'), '0', '1.005')],
            'JOURNAL_LINE_NOT_ONE_SIDED' => [new JournalLineData($this->accountId('6520'), '1.00', '1.00'), JournalLineData::credit($this->accountId('1100'), '0.00')],
            'JOURNAL_NEGATIVE_AMOUNT' => [JournalLineData::debit($this->accountId('6520'), '-1.00'), JournalLineData::credit($this->accountId('1100'), '-1.00')],
        ];

        foreach ($cases as $expected => $lines) {
            try {
                $this->posting->post($this->entry($lines));
                $this->fail("{$expected} was not raised.");
            } catch (BusinessRuleException $exception) {
                $this->assertSame($expected, $exception->errorCode);
            }
        }
    }

    public function test_manual_journals_cannot_touch_control_accounts(): void
    {
        $this->expectException(BusinessRuleException::class);

        try {
            $this->posting->post($this->entry([
                JournalLineData::debit($this->accountId('1200'), '500.00'),
                JournalLineData::credit($this->accountId('4010'), '500.00'),
            ]));
        } catch (BusinessRuleException $exception) {
            $this->assertSame('ACCOUNT_MANUAL_POSTING_BLOCKED', $exception->errorCode);
            throw $exception;
        }
    }

    public function test_duplicate_posting_of_the_same_business_event_is_prevented(): void
    {
        $data = $this->entry([
            JournalLineData::debit($this->accountId('1200'), '500.00'),
            JournalLineData::credit($this->accountId('4010'), '500.00'),
        ], source: JournalSource::SalesInvoice, sourceType: 'sales_invoice', sourceId: 42, event: 'posting');

        $this->posting->post($data);

        try {
            $this->posting->post($data);
            $this->fail('Duplicate posting was accepted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('DUPLICATE_POSTING', $exception->errorCode);
        }

        $this->assertSame(1, JournalEntry::query()->where('source_type', 'sales_invoice')->where('source_id', 42)->count());
    }

    public function test_reversal_creates_a_mirror_entry_and_can_happen_only_once(): void
    {
        $original = $this->posting->post($this->rentPayment('1234.56'));

        $reversal = $this->posting->reverse($original, 'Entered twice');

        $original->refresh();
        $this->assertSame(JournalStatus::Reversed, $original->status);
        $this->assertSame($original->id, $reversal->reversal_of_id);
        $this->assertSame(JournalStatus::Posted, $reversal->status);

        $originalLines = $original->lines->map(fn ($l) => [$l->account_id, (string) $l->debit, (string) $l->credit])->all();
        $mirrorLines = $reversal->lines->map(fn ($l) => [$l->account_id, (string) $l->credit, (string) $l->debit])->all();
        $this->assertEqualsCanonicalizing($originalLines, $mirrorLines);

        $net = DB::table('journal_entry_lines')->whereIn('journal_entry_id', [$original->id, $reversal->id])
            ->where('account_id', $this->accountId('6520'))->selectRaw('SUM(debit) - SUM(credit) AS n')->value('n');
        $this->assertSame('0.00', (string) $net);

        foreach ([[$original, 'JOURNAL_ALREADY_REVERSED'], [$reversal, 'CANNOT_REVERSE_REVERSAL']] as [$entry, $code]) {
            try {
                $this->posting->reverse($entry->fresh(), 'again');
                $this->fail("{$code} was not raised.");
            } catch (BusinessRuleException $exception) {
                $this->assertSame($code, $exception->errorCode);
            }
        }
    }

    public function test_drafts_are_editable_but_posted_entries_are_immutable_even_with_raw_sql(): void
    {
        $draft = $this->posting->createDraft($this->rentPayment());
        DB::table('journal_entries')->where('id', $draft->id)->update(['narration' => 'Corrected draft narration']);
        $posted = $this->posting->postDraft($draft->fresh());
        $this->assertSame(JournalStatus::Posted, $posted->status);

        $attempts = [
            fn () => DB::table('journal_entries')->where('id', $posted->id)->update(['narration' => 'tampered']),
            fn () => DB::table('journal_entries')->where('id', $posted->id)->delete(),
            fn () => DB::table('journal_entry_lines')->where('journal_entry_id', $posted->id)->update(['debit' => 1]),
            fn () => DB::table('journal_entry_lines')->where('journal_entry_id', $posted->id)->delete(),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail("Tampering attempt #{$index} succeeded.");
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }

        $this->assertSame('25000.00', (string) $posted->fresh()->total_debit);
    }

    public function test_database_refuses_to_post_an_unbalanced_entry_even_when_bypassing_the_service(): void
    {
        $draft = $this->posting->createDraft($this->rentPayment());
        DB::table('journal_entry_lines')->where('journal_entry_id', $draft->id)->where('debit', '>', 0)->update(['debit' => '1.00']);

        $this->expectException(QueryException::class);
        DB::table('journal_entries')->where('id', $draft->id)->update(['status' => 'posted', 'posted_at' => now()]);
    }

    public function test_posting_into_a_closed_period_is_blocked_and_reopening_is_audited(): void
    {
        $period = AccountingPeriod::query()->where('start_date', '2026-12-01')->firstOrFail();
        $periods = app(AccountingPeriodService::class);

        $periods->closePeriod($period);

        try {
            $this->posting->post($this->rentPayment());
            $this->fail('Posted into a closed period.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('PERIOD_CLOSED', $exception->errorCode);
        }

        $periods->reopenPeriod($period->fresh(), 'Late supplier bill');
        $this->assertDatabaseHas('audit_logs', ['event' => 'period_reopened']);
        $this->posting->post($this->rentPayment());
    }

    public function test_posting_without_a_financial_year_is_rejected(): void
    {
        try {
            $this->posting->post($this->entry([
                JournalLineData::debit($this->accountId('6520'), '1.00'),
                JournalLineData::credit($this->accountId('1100'), '1.00'),
            ], '2030-01-01'));
            $this->fail('Posted outside any financial year.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('NO_ACCOUNTING_PERIOD', $exception->errorCode);
        }
    }
}
