<?php

namespace App\Modules\Banking\Services;

use App\Modules\Accounting\Reports\LedgerQuery;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankReconciliationLine;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Ties a bank account's ledger to its bank statement.
 *
 * The accountant starts a reconciliation with the statement date and closing balance, ticks
 * the ledger lines that appear on the statement, and completes it once
 *   statement closing = statement opening + ticked lines.
 * A ledger line is ticked in at most one reconciliation. Lines that are not ticked are the
 * outstanding items (for example a cheque deposited but not yet cleared by the bank).
 */
class BankReconciliationService
{
    /** Statement and ledger dates further apart than this are not matched automatically (unless the reference matches). */
    private const MATCH_WINDOW_DAYS = 10;

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  string|null  $openingBalance  Only for the first reconciliation of an account; later ones open at the previous statement's closing balance.
     */
    public function start(int $accountId, string $statementDate, string $closingBalance, ?string $openingBalance, ?string $notes): BankReconciliation
    {
        return DB::transaction(function () use ($accountId, $statementDate, $closingBalance, $openingBalance, $notes): BankReconciliation {
            $account = CashBankAccount::query()->lockForUpdate()->findOrFail($accountId);
            if ($account->account_kind !== 'bank') {
                throw new BusinessRuleException('RECONCILIATION_ACCOUNT_INVALID', 'Only bank accounts are reconciled.');
            }
            if (BankReconciliation::query()->where('cash_bank_account_id', $account->id)->where('status', BankReconciliation::DRAFT)->exists()) {
                throw new BusinessRuleException('RECONCILIATION_IN_PROGRESS', 'Finish or discard the open reconciliation of this account first.', status: 409);
            }

            $previous = BankReconciliation::query()->where('cash_bank_account_id', $account->id)->where('status', BankReconciliation::COMPLETED)->orderByDesc('statement_date')->first();
            if ($previous !== null && $statementDate <= $previous->statement_date->toDateString()) {
                throw new BusinessRuleException('RECONCILIATION_DATE_INVALID', "The statement must end after {$previous->statement_date->toDateString()}, the last reconciled date.");
            }
            $opening = $previous !== null ? Decimal::money($previous->statement_closing_balance) : Decimal::money($openingBalance ?? '0');

            $reconciliation = BankReconciliation::query()->create([
                'cash_bank_account_id' => $account->id,
                'statement_date' => $statementDate,
                'statement_opening_balance' => (string) $opening,
                'statement_closing_balance' => (string) Decimal::money($closingBalance),
                'book_balance' => (string) $this->bookBalance($account, $statementDate),
                'difference' => '0.00',
                'status' => BankReconciliation::DRAFT,
                'notes' => $notes,
            ]);
            $this->refresh($reconciliation);
            $this->auditLogger->record('bank_reconciliation_started', 'banking', $reconciliation, newValues: ['account' => $account->code, 'statement_date' => $statementDate]);

            return $reconciliation->refresh();
        });
    }

    /** Updates the statement figures of a draft reconciliation. */
    public function updateStatement(BankReconciliation $reconciliation, string $closingBalance, ?string $openingBalance, ?string $notes): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $closingBalance, $openingBalance, $notes): BankReconciliation {
            $locked = $this->lockDraft($reconciliation);
            $hasPrevious = BankReconciliation::query()->where('cash_bank_account_id', $locked->cash_bank_account_id)->where('status', BankReconciliation::COMPLETED)->exists();
            $locked->forceFill([
                'statement_closing_balance' => (string) Decimal::money($closingBalance),
                'statement_opening_balance' => $hasPrevious || $openingBalance === null ? $locked->statement_opening_balance : (string) Decimal::money($openingBalance),
                'notes' => $notes,
            ])->save();
            $this->refresh($locked);

            return $locked->refresh();
        });
    }

    /**
     * Replaces the set of ticked ledger lines.
     *
     * @param  list<int>  $lineIds
     */
    public function tick(BankReconciliation $reconciliation, array $lineIds): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $lineIds): BankReconciliation {
            $locked = $this->lockDraft($reconciliation);
            $lineIds = array_values(array_unique($lineIds));

            $valid = $this->candidates($locked)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $unknown = array_diff($lineIds, $valid);
            if ($unknown !== []) {
                throw new BusinessRuleException('RECONCILIATION_LINE_INVALID', 'One of the ledger lines is not available for this reconciliation. It may be dated after the statement or already reconciled.', status: 422);
            }

            $this->applyTicks($locked, $this->withReversalPartners($lineIds, $valid));

            return $locked->refresh();
        });
    }

    /**
     * Imports the statement lines of a draft reconciliation (replacing any imported before)
     * and matches them to ledger lines.
     *
     * @param  list<array{date: string, description?: string|null, reference?: string|null, amount: string}>  $rows
     * @return array{imported: int, matched: int}
     */
    public function importStatement(BankReconciliation $reconciliation, array $rows): array
    {
        return DB::transaction(function () use ($reconciliation, $rows): array {
            $locked = $this->lockDraft($reconciliation);
            BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->delete();
            foreach ($rows as $row) {
                BankStatementLine::query()->create([
                    'bank_reconciliation_id' => $locked->id,
                    'line_date' => $row['date'],
                    'description' => isset($row['description']) ? mb_substr((string) $row['description'], 0, 500) : null,
                    'reference' => isset($row['reference']) ? mb_substr((string) $row['reference'], 0, 100) : null,
                    'amount' => (string) Decimal::money($row['amount']),
                ]);
            }
            $matched = $this->matchStatement($locked);
            $this->auditLogger->record('bank_statement_imported', 'banking', $locked, newValues: ['lines' => count($rows), 'matched' => $matched]);

            return ['imported' => count($rows), 'matched' => $matched];
        });
    }

    /**
     * Matches the statement lines still open (for example after a bank charge was recorded)
     * and ticks reversed entries together with their reversals.
     *
     * @return int number of statement lines matched
     */
    public function autoMatch(BankReconciliation $reconciliation): int
    {
        return DB::transaction(fn (): int => $this->matchStatement($this->lockDraft($reconciliation)));
    }

    /** Matches one statement line to a ledger line, or removes its match when $ledgerLineId is null. */
    public function matchLine(BankReconciliation $reconciliation, int $statementLineId, ?int $ledgerLineId): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $statementLineId, $ledgerLineId): BankReconciliation {
            $locked = $this->lockDraft($reconciliation);
            /** @var BankStatementLine $statement */
            $statement = BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->lockForUpdate()->findOrFail($statementLineId);
            $ticked = $this->tickedIds($locked);

            if ($ledgerLineId === null) {
                $previous = $statement->journal_entry_line_id;
                $statement->forceFill(['journal_entry_line_id' => null, 'match_method' => null])->save();
                if ($previous !== null) {
                    $drop = [(int) $previous, ...array_values($this->partnerMap([(int) $previous]))];
                    $stillMatched = BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->whereIn('journal_entry_line_id', $drop)->pluck('journal_entry_line_id')->map(fn ($id): int => (int) $id)->all();
                    $this->applyTicks($locked, array_values(array_diff($ticked, array_diff($drop, $stillMatched))));
                }

                return $locked->refresh();
            }

            $candidates = $this->candidates($locked);
            $candidate = $candidates->first(fn ($row): bool => (int) $row->id === $ledgerLineId);
            if ($candidate === null) {
                throw new BusinessRuleException('RECONCILIATION_LINE_INVALID', 'That ledger line is not available for this reconciliation.', status: 422);
            }
            if (! Decimal::money((string) $statement->amount)->isEqualTo(Decimal::money($candidate->debit)->minus(Decimal::money($candidate->credit)))) {
                throw new BusinessRuleException('STATEMENT_AMOUNT_MISMATCH', 'The statement line and the ledger line have different amounts.', status: 422);
            }
            if (BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->where('journal_entry_line_id', $ledgerLineId)->where('id', '!=', $statement->id)->exists()) {
                throw new BusinessRuleException('LEDGER_LINE_MATCHED', 'That ledger line is already matched to another statement line.', status: 409);
            }
            $statement->forceFill(['journal_entry_line_id' => $ledgerLineId, 'match_method' => 'manual'])->save();
            $valid = $candidates->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $this->applyTicks($locked, $this->withReversalPartners([...$ticked, $ledgerLineId], $valid));

            return $locked->refresh();
        });
    }

    /** @return int number of statement lines matched in this run */
    private function matchStatement(BankReconciliation $locked): int
    {
        $candidates = $this->candidates($locked);
        $ticked = array_flip($this->tickedIds($locked));
        $taken = array_flip(BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->whereNotNull('journal_entry_line_id')->pluck('journal_entry_line_id')->map(fn ($id): int => (int) $id)->all());
        $pool = $candidates->filter(fn ($row): bool => ! isset($ticked[(int) $row->id]) && ! isset($taken[(int) $row->id]))->values();

        $matched = 0;
        $open = BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->whereNull('journal_entry_line_id')->orderBy('line_date')->orderBy('id')->get();
        foreach ($open as $statement) {
            $best = null;
            $bestScore = null;
            foreach ($pool as $index => $row) {
                if (! Decimal::money((string) $statement->amount)->isEqualTo(Decimal::money($row->debit)->minus(Decimal::money($row->credit)))) {
                    continue;
                }
                $days = abs((int) round((strtotime((string) $row->entry_date) - $statement->line_date->getTimestamp()) / 86400));
                $reference = trim((string) $statement->reference);
                $referenced = $reference !== '' && collect([$row->source_reference, $row->entry_number, $row->description])->contains(fn ($text): bool => $text !== null && stripos((string) $text, $reference) !== false);
                if (! $referenced && $days > self::MATCH_WINDOW_DAYS) {
                    continue;
                }
                $score = ($referenced ? 0 : 1000) + $days;
                if ($bestScore === null || $score < $bestScore) {
                    $best = $index;
                    $bestScore = $score;
                }
            }
            if ($best !== null) {
                $row = $pool[$best];
                $statement->forceFill(['journal_entry_line_id' => (int) $row->id, 'match_method' => 'auto'])->save();
                $ticked[(int) $row->id] = true;
                $pool->forget($best);
                $matched++;
            }
        }

        // A reversed entry and its reversal net to zero: tick both without waiting for the user.
        $valid = $candidates->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $remaining = array_values(array_diff($valid, array_keys($ticked)));
        foreach ($this->partnerMap($remaining) as $id => $partner) {
            if (in_array($partner, $remaining, true)) {
                $ticked[$id] = true;
                $ticked[$partner] = true;
            }
        }
        $this->applyTicks($locked, array_keys($ticked));

        return $matched;
    }

    /**
     * Adds, for every line of a reversed entry or of its reversal, the matching line of the other
     * entry, so the two are always ticked together. Partners that cannot be ticked (for example
     * dated after the statement) are left out.
     *
     * @param  list<int>  $lineIds
     * @param  list<int>  $valid
     * @return list<int>
     */
    private function withReversalPartners(array $lineIds, array $valid): array
    {
        $ids = array_values(array_unique(array_map('intval', $lineIds)));
        foreach ($this->partnerMap($ids) as $partner) {
            if (in_array($partner, $valid, true)) {
                $ids[] = $partner;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Maps a ledger line to the line that reverses it (or that it reverses): same account and
     * line number in the entry linked by reversal_of_id.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    public function partnerMap(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $map = [];
        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('journal_entries as o', function ($join): void {
                $join->on('o.id', '=', 'e.reversal_of_id')->orOn('o.reversal_of_id', '=', 'e.id');
            })
            ->join('journal_entry_lines as p', function ($join): void {
                $join->on('p.journal_entry_id', '=', 'o.id')->on('p.line_number', '=', 'l.line_number')->on('p.account_id', '=', 'l.account_id');
            })
            ->whereIn('l.id', $ids)
            ->select('l.id as line_id', 'p.id as partner_id')
            ->get();
        foreach ($rows as $row) {
            $map[(int) $row->line_id] = (int) $row->partner_id;
        }

        return $map;
    }

    /** @return list<int> */
    private function tickedIds(BankReconciliation $reconciliation): array
    {
        return BankReconciliationLine::query()->where('bank_reconciliation_id', $reconciliation->id)->pluck('journal_entry_line_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Stores the ticked set, drops statement matches whose ledger line is no longer ticked and
     * recomputes the difference.
     *
     * @param  list<int>  $lineIds
     */
    private function applyTicks(BankReconciliation $locked, array $lineIds): void
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        $amounts = DB::table('journal_entry_lines')->whereIn('id', $lineIds)->selectRaw('id, debit - credit AS net')->pluck('net', 'id');
        BankReconciliationLine::query()->where('bank_reconciliation_id', $locked->id)->delete();
        foreach ($lineIds as $lineId) {
            BankReconciliationLine::query()->create([
                'bank_reconciliation_id' => $locked->id,
                'journal_entry_line_id' => $lineId,
                'amount' => (string) Decimal::money($amounts[$lineId]),
            ]);
        }
        BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->whereNotNull('journal_entry_line_id')
            ->whereNotIn('journal_entry_line_id', $lineIds === [] ? [0] : $lineIds)->update(['journal_entry_line_id' => null, 'match_method' => null]);
        $this->refresh($locked);
    }

    public function complete(BankReconciliation $reconciliation): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation): BankReconciliation {
            $locked = $this->lockDraft($reconciliation);
            $this->refresh($locked);
            $unmatched = BankStatementLine::query()->where('bank_reconciliation_id', $locked->id)->whereNull('journal_entry_line_id')->count();
            if ($unmatched > 0) {
                throw new BusinessRuleException('RECONCILIATION_UNMATCHED_STATEMENT', "{$unmatched} statement line(s) are not matched to the ledger. Match them, record the missing bank charge or interest, or import the statement again.", status: 409);
            }
            if (! Decimal::money($locked->difference)->isZero()) {
                throw new BusinessRuleException('RECONCILIATION_DIFFERENCE', "The statement and the ticked ledger lines differ by {$locked->difference}. Tick the missing lines or correct the closing balance.", status: 409);
            }
            $locked->forceFill(['status' => BankReconciliation::COMPLETED, 'completed_at' => now(), 'completed_by' => Auth::id()])->save();
            $this->auditLogger->record('bank_reconciliation_completed', 'banking', $locked, newValues: ['statement_date' => $locked->statement_date->toDateString(), 'closing' => $locked->statement_closing_balance]);

            return $locked->refresh();
        });
    }

    /** Opens the most recent completed reconciliation again so it can be corrected. */
    public function reopen(BankReconciliation $reconciliation, string $reason): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $reason): BankReconciliation {
            /** @var BankReconciliation $locked */
            $locked = BankReconciliation::query()->lockForUpdate()->findOrFail($reconciliation->id);
            if ($locked->status !== BankReconciliation::COMPLETED) {
                throw new BusinessRuleException('RECONCILIATION_NOT_COMPLETED', 'Only a completed reconciliation can be reopened.', status: 409);
            }
            $latest = BankReconciliation::query()->where('cash_bank_account_id', $locked->cash_bank_account_id)->where('status', BankReconciliation::COMPLETED)->max('statement_date');
            if ($latest !== $locked->statement_date->toDateString()) {
                throw new BusinessRuleException('RECONCILIATION_NOT_LATEST', 'Only the latest reconciliation of an account can be reopened.', status: 409);
            }
            if (BankReconciliation::query()->where('cash_bank_account_id', $locked->cash_bank_account_id)->where('status', BankReconciliation::DRAFT)->exists()) {
                throw new BusinessRuleException('RECONCILIATION_IN_PROGRESS', 'Finish or discard the open reconciliation of this account first.', status: 409);
            }
            $locked->forceFill(['status' => BankReconciliation::DRAFT, 'completed_at' => null, 'completed_by' => null])->save();
            $this->auditLogger->record('bank_reconciliation_reopened', 'banking', $locked, newValues: ['reason' => $reason]);

            return $locked->refresh();
        });
    }

    public function discard(BankReconciliation $reconciliation): void
    {
        DB::transaction(function () use ($reconciliation): void {
            $locked = $this->lockDraft($reconciliation);
            $this->auditLogger->record('bank_reconciliation_discarded', 'banking', $locked, newValues: ['statement_date' => $locked->statement_date->toDateString()]);
            $locked->delete();
        });
    }

    /**
     * Ledger lines of the bank account that can be ticked: dated on or before the statement
     * date and not ticked in another reconciliation. Includes the lines ticked in this one.
     */
    public function candidates(BankReconciliation $reconciliation): Collection
    {
        $account = $reconciliation->account ?? CashBankAccount::query()->findOrFail($reconciliation->cash_bank_account_id);

        return LedgerQuery::lines((int) $account->branch_id)
            ->where('l.account_id', $account->gl_account_id)
            ->where('l.entry_date', '<=', $reconciliation->statement_date->toDateString())
            ->whereNotExists(function (Builder $q) use ($reconciliation): void {
                $q->select(DB::raw(1))->from('bank_reconciliation_lines as r')
                    ->whereColumn('r.journal_entry_line_id', 'l.id')
                    ->where('r.bank_reconciliation_id', '!=', $reconciliation->id);
            })
            ->selectRaw('l.id, l.entry_date, e.entry_number, e.journal_source, e.source_type, e.source_reference, e.narration, l.description, l.debit, l.credit')
            ->orderBy('l.entry_date')->orderBy('l.id')
            ->get();
    }

    /** Recomputes the book balance and the difference from the ticked lines. */
    private function refresh(BankReconciliation $reconciliation): void
    {
        $account = CashBankAccount::query()->findOrFail($reconciliation->cash_bank_account_id);
        $ticked = Decimal::money(Decimal::sum(BankReconciliationLine::query()->where('bank_reconciliation_id', $reconciliation->id)->pluck('amount')));
        $difference = Decimal::money($reconciliation->statement_closing_balance)->minus(Decimal::money($reconciliation->statement_opening_balance))->minus($ticked);

        $reconciliation->forceFill([
            'book_balance' => (string) $this->bookBalance($account, $reconciliation->statement_date->toDateString()),
            'difference' => (string) Decimal::money($difference),
        ])->save();
    }

    private function bookBalance(CashBankAccount $account, string $asOf): BigDecimal
    {
        return Decimal::money((string) LedgerQuery::lines((int) $account->branch_id)
            ->where('l.account_id', $account->gl_account_id)
            ->where('l.entry_date', '<=', $asOf)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS net')
            ->value('net'));
    }

    private function lockDraft(BankReconciliation $reconciliation): BankReconciliation
    {
        /** @var BankReconciliation $locked */
        $locked = BankReconciliation::query()->lockForUpdate()->findOrFail($reconciliation->id);
        if ($locked->status !== BankReconciliation::DRAFT) {
            throw new BusinessRuleException('RECONCILIATION_COMPLETED', 'This reconciliation is completed. Reopen it to change it.', status: 409);
        }

        return $locked;
    }
}
