<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Enums\JournalStatus;
use App\Modules\Accounting\Events\JournalEntryPosted;
use App\Modules\Accounting\Events\JournalEntryReversed;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountingPeriod;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\BranchGuard;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY entry point that creates, posts or reverses journal entries.
 *
 * Guarantees for every posted entry:
 *  - total debit = total credit (> 0), every line strictly one-sided and positive;
 *  - all accounts exist and are active (manual journals cannot touch control accounts);
 *  - the accounting period is open (shared period lock held until commit);
 *  - one business event (source_type, source_id, source_event) posts at most once;
 *  - posted entries are immutable; corrections are made by reversal entries;
 *  - posting user and timestamp are recorded, and an audit record is written atomically.
 *
 * All methods run in a database transaction (joining the caller's transaction if any), so
 * a document's stock movements, ledger entries and journal commit or roll back together.
 */
class JournalPostingService
{
    public function __construct(
        private readonly AccountingPeriodService $periods,
        private readonly DocumentNumberService $numbers,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Validates and posts a journal entry in one step (used by automatic posting rules).
     */
    public function post(JournalEntryData $data): JournalEntry
    {
        return DB::transaction(function () use ($data): JournalEntry {
            $this->guardDuplicateSource($data);
            $entry = $this->persistDraft($data, isManual: $data->source === JournalSource::Manual);

            return $this->finalisePosting($entry);
        });
    }

    /**
     * Saves a manual journal as a draft (editable/deletable until posted).
     */
    public function createDraft(JournalEntryData $data): JournalEntry
    {
        if ($data->source !== JournalSource::Manual) {
            throw new BusinessRuleException('INVALID_JOURNAL_SOURCE', 'Only manual journals can be saved as drafts.');
        }

        return DB::transaction(fn (): JournalEntry => $this->persistDraft($data, isManual: true));
    }

    /**
     * Posts an existing draft entry.
     */
    public function postDraft(JournalEntry $draft): JournalEntry
    {
        return DB::transaction(function () use ($draft): JournalEntry {
            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->with('lines')->lockForUpdate()->findOrFail($draft->id);
            if ($entry->status !== JournalStatus::Draft) {
                throw new BusinessRuleException('JOURNAL_NOT_DRAFT', "Journal {$entry->entry_number} is already {$entry->status->value}.");
            }

            $lines = $entry->lines->map(fn ($line) => new JournalLineData(
                (int) $line->account_id,
                (string) $line->debit,
                (string) $line->credit,
                $line->description,
            ))->all();
            $this->validateLines($lines, isManual: $entry->journal_source === JournalSource::Manual);

            $period = $this->periods->lockOpenPeriodFor($entry->entry_date->toDateString());
            if ($period->id !== $entry->accounting_period_id) {
                $this->retarget($entry, $period);
            }

            return $this->finalisePosting($entry);
        });
    }

    /**
     * Deletes a draft journal entry. Posted entries can only be reversed.
     */
    public function deleteDraft(JournalEntry $draft): void
    {
        DB::transaction(function () use ($draft): void {
            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->lockForUpdate()->findOrFail($draft->id);
            if ($entry->status !== JournalStatus::Draft) {
                throw new BusinessRuleException('JOURNAL_NOT_DRAFT', 'Only draft journal entries can be deleted.');
            }
            $this->auditLogger->record('journal_draft_deleted', 'accounting', $entry, $entry->only(['entry_number', 'narration', 'total_debit']));
            $entry->delete();
        });
    }

    /**
     * Creates and posts the mirror entry of a posted journal, then marks the original reversed.
     */
    public function reverse(JournalEntry $original, string $reason, ?string $reversalDate = null): JournalEntry
    {
        if (trim($reason) === '') {
            throw new BusinessRuleException('REVERSAL_REASON_REQUIRED', 'A reason is required to reverse a journal entry.');
        }

        return DB::transaction(function () use ($original, $reason, $reversalDate): JournalEntry {
            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->with('lines')->lockForUpdate()->findOrFail($original->id);

            if ($entry->status === JournalStatus::Reversed) {
                throw new BusinessRuleException('JOURNAL_ALREADY_REVERSED', "Journal {$entry->entry_number} has already been reversed.");
            }
            if ($entry->status !== JournalStatus::Posted) {
                throw new BusinessRuleException('JOURNAL_NOT_POSTED', 'Only posted journal entries can be reversed.');
            }
            if ($entry->reversal_of_id !== null) {
                throw new BusinessRuleException('CANNOT_REVERSE_REVERSAL', 'A reversal entry cannot itself be reversed; post a new entry instead.');
            }

            $date = $reversalDate ?? ($this->periods->isOpen($entry->entry_date->toDateString())
                ? $entry->entry_date->toDateString()
                : BusinessClock::todayString());

            $lines = $entry->lines->map(fn ($line) => new JournalLineData(
                (int) $line->account_id,
                (string) $line->credit,
                (string) $line->debit,
                'Reversal: '.($line->description ?? $entry->narration),
                array_filter($line->only([
                    'customer_id', 'supplier_id', 'cash_bank_account_id', 'warehouse_id',
                    'sales_representative_id', 'tax_type_id',
                ]), fn ($value) => $value !== null),
            ))->all();

            $reversal = $this->persistDraft(new JournalEntryData(
                branchId: (int) $entry->branch_id,
                entryDate: $date,
                source: JournalSource::Reversal,
                narration: mb_substr("Reversal of {$entry->entry_number}: {$reason}", 0, 500),
                lines: $lines,
                sourceType: 'journal_entry',
                sourceId: (int) $entry->id,
                sourceEvent: 'reversal',
                sourceReference: $entry->entry_number,
            ), isManual: false, reversalOfId: (int) $entry->id);

            $reversal = $this->finalisePosting($reversal);

            $entry->forceFill([
                'status' => JournalStatus::Reversed,
                'reversed_at' => now(),
                'reversal_reason' => mb_substr($reason, 0, 500),
            ])->save();

            $this->auditLogger->record('journal_reversed', 'accounting', $entry,
                ['status' => JournalStatus::Posted->value],
                ['status' => JournalStatus::Reversed->value, 'reversal_entry' => $reversal->entry_number],
                $reason,
            );
            JournalEntryReversed::dispatch($entry, $reversal);

            return $reversal;
        });
    }

    /**
     * Finds the journal entry produced by a business event, if any.
     */
    public function findBySource(string $sourceType, int $sourceId, string $sourceEvent): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('source_event', $sourceEvent)
            ->first();
    }

    private function persistDraft(JournalEntryData $data, bool $isManual, ?int $reversalOfId = null): JournalEntry
    {
        if (($data->sourceType === null) !== ($data->sourceId === null)) {
            throw new BusinessRuleException('INVALID_JOURNAL_SOURCE', 'source_type and source_id must be provided together.');
        }

        [$totalDebit, $totalCredit] = $this->validateLines($data->lines, $isManual);
        // A reversal mirrors an entry that already exists, so it is never blocked.
        if ($reversalOfId === null) {
            $this->assertLinesBelongToBranch($data);
        }
        $period = $this->periods->lockOpenPeriodFor($data->entryDate);

        try {
            $entry = JournalEntry::query()->create([
                'entry_number' => $this->numbers->next('journal_entry', $data->entryDate),
                'branch_id' => $data->branchId,
                'financial_year_id' => $period->financial_year_id,
                'accounting_period_id' => $period->id,
                'entry_date' => $data->entryDate,
                'journal_source' => $data->source,
                'source_type' => $data->sourceType,
                'source_id' => $data->sourceId,
                'source_event' => $data->sourceType !== null ? ($data->sourceEvent ?? 'posting') : null,
                'source_reference' => $data->sourceReference,
                'narration' => mb_substr($data->narration, 0, 500),
                'status' => JournalStatus::Draft,
                'total_debit' => (string) $totalDebit,
                'total_credit' => (string) $totalCredit,
                'currency_code' => config('erp.base_currency'),
                'exchange_rate' => '1',
                'reversal_of_id' => $reversalOfId,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->duplicatePosting($data, $exception);
        }

        $rows = [];
        foreach ($data->lines as $index => $line) {
            $rows[] = [
                'journal_entry_id' => $entry->id,
                'line_number' => $index + 1,
                'account_id' => $line->accountId,
                'entry_date' => $data->entryDate,
                'debit' => (string) Decimal::money($line->debit),
                'credit' => (string) Decimal::money($line->credit),
                'description' => $line->description !== null ? mb_substr($line->description, 0, 255) : null,
                'branch_id' => $data->branchId,
                'customer_id' => $line->dimensions['customer_id'] ?? null,
                'supplier_id' => $line->dimensions['supplier_id'] ?? null,
                'cash_bank_account_id' => $line->dimensions['cash_bank_account_id'] ?? null,
                'warehouse_id' => $line->dimensions['warehouse_id'] ?? null,
                'sales_representative_id' => $line->dimensions['sales_representative_id'] ?? null,
                'tax_type_id' => $line->dimensions['tax_type_id'] ?? null,
                'created_at' => now(),
            ];
        }
        $entry->lines()->insert($rows);

        return $entry;
    }

    private function finalisePosting(JournalEntry $entry): JournalEntry
    {
        $entry->forceFill([
            'status' => JournalStatus::Posted,
            'posted_at' => now(),
            'posted_by' => Auth::id(),
        ])->save();

        $this->auditLogger->record('journal_posted', 'accounting', $entry, newValues: [
            'entry_number' => $entry->entry_number,
            'entry_date' => $entry->entry_date->toDateString(),
            'source' => $entry->journal_source->value,
            'source_reference' => $entry->source_reference,
            'total' => (string) $entry->total_debit,
        ]);
        JournalEntryPosted::dispatch($entry);

        return $entry;
    }

    private function assertLinesBelongToBranch(JournalEntryData $data): void
    {
        $dimensions = array_map(fn (JournalLineData $line): array => $line->dimensions, $data->lines);

        app(BranchGuard::class)->assertSameBranch($data->branchId, [
            'customers' => array_column($dimensions, 'customer_id'),
            'cash_bank_accounts' => array_column($dimensions, 'cash_bank_account_id'),
            'warehouses' => array_column($dimensions, 'warehouse_id'),
            'sales_representatives' => array_column($dimensions, 'sales_representative_id'),
        ]);
    }

    /**
     * @param  list<JournalLineData>  $lines
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function validateLines(array $lines, bool $isManual): array
    {
        if (count($lines) < 2) {
            throw new BusinessRuleException('JOURNAL_TOO_FEW_LINES', 'A journal entry needs at least two lines.');
        }

        $totalDebit = BigDecimal::zero();
        $totalCredit = BigDecimal::zero();

        foreach ($lines as $index => $line) {
            $debit = Decimal::of($line->debit);
            $credit = Decimal::of($line->credit);
            $lineNo = $index + 1;

            if ($debit->getScale() > 2 && ! $debit->isEqualTo(Decimal::money($debit))
                || $credit->getScale() > 2 && ! $credit->isEqualTo(Decimal::money($credit))) {
                throw new BusinessRuleException('JOURNAL_INVALID_PRECISION', "Line {$lineNo}: amounts must have at most 2 decimal places.");
            }
            if ($debit->isNegative() || $credit->isNegative()) {
                throw new BusinessRuleException('JOURNAL_NEGATIVE_AMOUNT', "Line {$lineNo}: amounts cannot be negative.");
            }
            if ($debit->isZero() === $credit->isZero()) {
                throw new BusinessRuleException('JOURNAL_LINE_NOT_ONE_SIDED', "Line {$lineNo}: enter either a debit or a credit amount.");
            }

            $totalDebit = $totalDebit->plus($debit);
            $totalCredit = $totalCredit->plus($credit);
        }

        if (! $totalDebit->isEqualTo($totalCredit)) {
            throw new BusinessRuleException('JOURNAL_NOT_BALANCED', "Total debit ({$totalDebit}) does not equal total credit ({$totalCredit}).", [
                'total_debit' => (string) Decimal::money($totalDebit),
                'total_credit' => (string) Decimal::money($totalCredit),
            ]);
        }

        $this->validateAccounts(array_map(fn (JournalLineData $line): int => $line->accountId, $lines), $isManual);

        return [Decimal::money($totalDebit), Decimal::money($totalCredit)];
    }

    /**
     * @param  list<int>  $accountIds
     */
    private function validateAccounts(array $accountIds, bool $isManual): void
    {
        $accounts = Account::query()->whereIn('id', array_unique($accountIds))->get()->keyBy('id');

        foreach (array_unique($accountIds) as $accountId) {
            $account = $accounts->get($accountId);
            if ($account === null) {
                throw new BusinessRuleException('ACCOUNT_NOT_FOUND', "Account #{$accountId} does not exist.");
            }
            if (! $account->is_active) {
                throw new BusinessRuleException('ACCOUNT_INACTIVE', "Account {$account->code} {$account->name} is inactive.");
            }
            if ($isManual && ($account->is_control_account || ! $account->allow_manual_entries)) {
                throw new BusinessRuleException('ACCOUNT_MANUAL_POSTING_BLOCKED', "Account {$account->code} {$account->name} only accepts system postings.");
            }
        }
    }

    private function guardDuplicateSource(JournalEntryData $data): void
    {
        if ($data->sourceType === null || $data->sourceId === null) {
            return;
        }

        $existing = $this->findBySource($data->sourceType, $data->sourceId, $data->sourceEvent ?? 'posting');
        if ($existing !== null) {
            throw new BusinessRuleException('DUPLICATE_POSTING', "This transaction has already been posted as journal {$existing->entry_number}.", [
                'journal_entry' => $existing->entry_number,
            ], 409);
        }
    }

    private function duplicatePosting(JournalEntryData $data, UniqueConstraintViolationException $exception): BusinessRuleException
    {
        return new BusinessRuleException(
            'DUPLICATE_POSTING',
            "The transaction {$data->sourceType}#{$data->sourceId} ({$data->sourceEvent}) has already been posted.",
            status: 409,
            previous: $exception,
        );
    }

    private function retarget(JournalEntry $entry, AccountingPeriod $period): void
    {
        $entry->forceFill([
            'accounting_period_id' => $period->id,
            'financial_year_id' => $period->financial_year_id,
        ])->save();
    }
}
