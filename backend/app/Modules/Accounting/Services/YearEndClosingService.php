<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\AccountingPeriod;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Reports\LedgerQuery;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Year-end closing (BD-08 default): for every branch, one closing entry dated the last day of
 * the year moves each income, cost of sales and expense balance to retained earnings. The year
 * and all its periods are then closed. Only a user with period permission reopens a year, always
 * with a reason; reopening reverses the closing entries.
 */
class YearEndClosingService
{
    public const SOURCE_TYPE = 'financial_year';

    public function __construct(
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * What closing would do, without posting anything.
     *
     * @return array{profit: string, branches: list<array{branch_id: int, profit: string, accounts: int}>, blockers: list<string>}
     */
    public function preview(FinancialYear $year): array
    {
        $branches = [];
        $total = Decimal::money('0');
        foreach ($this->balancesByBranch($year) as $branchId => $rows) {
            $profit = Decimal::money(Decimal::sum(array_map(fn (array $r): string => (string) $r['credit_net'], $rows)));
            $branches[] = ['branch_id' => (int) $branchId, 'profit' => (string) $profit, 'accounts' => count($rows)];
            $total = $total->plus($profit);
        }

        return ['profit' => (string) Decimal::money($total), 'branches' => $branches, 'blockers' => $this->blockers($year)];
    }

    public function close(FinancialYear $year): FinancialYear
    {
        return DB::transaction(function () use ($year): FinancialYear {
            /** @var FinancialYear $locked */
            $locked = FinancialYear::query()->lockForUpdate()->findOrFail($year->id);
            if ($locked->status !== PeriodStatus::Open) {
                throw new BusinessRuleException('FINANCIAL_YEAR_CLOSED', "Financial year {$locked->code} is already closed.", status: 409);
            }
            $blockers = $this->blockers($locked);
            if ($blockers !== []) {
                throw new BusinessRuleException('YEAR_CLOSING_BLOCKED', $blockers[0], ['blockers' => $blockers], 409);
            }

            $retained = $this->accounts->idFor(AccountMappingKey::RetainedEarnings);
            $date = $locked->end_date->toDateString();
            $entries = [];
            foreach ($this->balancesByBranch($locked) as $branchId => $rows) {
                $lines = [];
                $profit = Decimal::money('0');
                foreach ($rows as $row) {
                    $net = Decimal::money($row['credit_net']); // credit minus debit: positive for income
                    if ($net->isZero()) {
                        continue;
                    }
                    $lines[] = $net->isPositive()
                        ? JournalLineData::debit((int) $row['account_id'], $net, "Close {$row['code']} to retained earnings")
                        : JournalLineData::credit((int) $row['account_id'], $net->abs(), "Close {$row['code']} to retained earnings");
                    $profit = $profit->plus($net);
                }
                if ($lines === []) {
                    continue;
                }
                $lines[] = $profit->isPositive()
                    ? JournalLineData::credit($retained, $profit, "Profit for {$locked->code}")
                    : JournalLineData::debit($retained, $profit->abs(), "Loss for {$locked->code}");
                if ($profit->isZero()) {
                    array_pop($lines);
                }

                $attempt = DB::table('journal_entries')->where('source_type', self::SOURCE_TYPE)->where('source_id', $locked->id)->where('source_event', 'like', "closing-b{$branchId}-%")->count() + 1;
                $entries[] = $this->journals->post(new JournalEntryData(
                    branchId: (int) $branchId,
                    entryDate: $date,
                    source: JournalSource::PeriodClosing,
                    narration: "Year-end closing {$locked->code}",
                    lines: $lines,
                    sourceType: self::SOURCE_TYPE,
                    sourceId: (int) $locked->id,
                    sourceEvent: "closing-b{$branchId}-{$attempt}",
                    sourceReference: $locked->code,
                ))->entry_number;
            }

            AccountingPeriod::query()->where('financial_year_id', $locked->id)->where('status', PeriodStatus::Open)
                ->update(['status' => PeriodStatus::Closed, 'closed_at' => now(), 'closed_by' => Auth::id()]);
            $locked->forceFill(['status' => PeriodStatus::Closed, 'closed_at' => now(), 'closed_by' => Auth::id()])->save();
            $this->auditLogger->record('financial_year_closed', 'accounting', $locked, ['status' => 'open'], ['status' => 'closed', 'entries' => $entries]);

            return $locked->load('periods');
        });
    }

    public function reopen(FinancialYear $year, string $reason): FinancialYear
    {
        return DB::transaction(function () use ($year, $reason): FinancialYear {
            /** @var FinancialYear $locked */
            $locked = FinancialYear::query()->lockForUpdate()->findOrFail($year->id);
            if ($locked->status !== PeriodStatus::Closed) {
                throw new BusinessRuleException('FINANCIAL_YEAR_OPEN', "Financial year {$locked->code} is not closed.", status: 409);
            }
            if (FinancialYear::query()->where('start_date', '>', $locked->start_date)->where('status', PeriodStatus::Closed)->exists()) {
                throw new BusinessRuleException('LATER_YEAR_CLOSED', 'Reopen the later financial years first, latest first.', status: 409);
            }

            // The closing entries sit in the last period; it must be open for their reversal.
            $last = AccountingPeriod::query()->where('financial_year_id', $locked->id)->orderByDesc('period_number')->lockForUpdate()->firstOrFail();
            $locked->forceFill(['status' => PeriodStatus::Open, 'closed_at' => null, 'closed_by' => null])->save();
            $last->forceFill(['status' => PeriodStatus::Open, 'closed_at' => null, 'closed_by' => null])->save();

            $closing = JournalEntry::query()->where('source_type', self::SOURCE_TYPE)->where('source_id', $locked->id)
                ->where('journal_source', JournalSource::PeriodClosing->value)->where('status', 'posted')->get();
            foreach ($closing as $entry) {
                $this->journals->reverse($entry, "Financial year {$locked->code} reopened: {$reason}", $locked->end_date->toDateString());
            }
            $this->auditLogger->record('financial_year_reopened', 'accounting', $locked, ['status' => 'closed'], ['status' => 'open'], $reason);

            return $locked->load('periods');
        });
    }

    /** @return list<string> */
    private function blockers(FinancialYear $year): array
    {
        $blockers = [];
        if (FinancialYear::query()->where('start_date', '<', $year->start_date)->where('status', PeriodStatus::Open)->exists()) {
            $blockers[] = 'Close the earlier financial years first.';
        }
        $drafts = DB::table('journal_entries as e')->join('accounting_periods as p', 'p.id', '=', 'e.accounting_period_id')
            ->where('p.financial_year_id', $year->id)->where('e.status', 'draft')->count();
        if ($drafts > 0) {
            $blockers[] = "Post or delete {$drafts} draft journal entries in this year first.";
        }
        $lastPeriod = AccountingPeriod::query()->where('financial_year_id', $year->id)->orderByDesc('period_number')->first();
        if ($lastPeriod !== null && $lastPeriod->status !== PeriodStatus::Open) {
            $blockers[] = "Reopen {$lastPeriod->name}: the closing entries are posted into the last period.";
        }

        return $blockers;
    }

    /**
     * Profit and loss balances of the year per branch (closing entries already posted excluded).
     *
     * @return array<int, list<array{account_id: int, code: string, credit_net: string}>>
     */
    private function balancesByBranch(FinancialYear $year): array
    {
        $rows = LedgerQuery::excludingClosing(LedgerQuery::lines())
            ->whereBetween('l.entry_date', [$year->start_date->toDateString(), $year->end_date->toDateString()])
            ->whereIn('c.account_type', [AccountType::Income->value, AccountType::CostOfSales->value, AccountType::Expense->value])
            ->groupBy('l.branch_id', 'a.id', 'a.code')->orderBy('l.branch_id')->orderBy('a.code')
            ->selectRaw('l.branch_id, a.id AS account_id, a.code, SUM(l.credit) - SUM(l.debit) AS credit_net')
            ->get();

        $byBranch = [];
        foreach ($rows as $row) {
            $byBranch[(int) $row->branch_id][] = ['account_id' => (int) $row->account_id, 'code' => (string) $row->code, 'credit_net' => (string) $row->credit_net];
        }

        return $byBranch;
    }
}
