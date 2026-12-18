<?php

namespace App\Modules\Accounting\Reports;

use App\Modules\Accounting\Enums\JournalStatus;
use App\Modules\Core\Support\BranchAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Base query over ledger-affecting journal lines (posted + reversed entries; drafts excluded).
 * Every financial report is built on this query, so all reports agree with each other and
 * are traceable to individual journal lines.
 */
final class LedgerQuery
{
    /**
     * Leaves out year-end closing entries and their reversals, so profit and loss shows what the
     * business earned rather than the transfer to retained earnings.
     */
    public static function excludingClosing(Builder $query): Builder
    {
        return $query->where('e.journal_source', '!=', 'period_closing')
            ->where(fn (Builder $q) => $q->whereNull('e.reversal_of_id')->orWhereNotIn('e.reversal_of_id', DB::table('journal_entries')->where('journal_source', 'period_closing')->select('id')));
    }

    public static function lines(?int $branchId = null): Builder
    {
        $branchId = BranchAccess::lockedBranchId() ?? $branchId;

        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('account_categories as c', 'c.id', '=', 'a.account_category_id')
            ->whereIn('e.status', JournalStatus::ledgerStatuses())
            ->when($branchId !== null, fn (Builder $query) => $query->where('l.branch_id', $branchId));
    }
}
