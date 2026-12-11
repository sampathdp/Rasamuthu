<?php

namespace App\Modules\Accounting\Reports;

use App\Modules\Accounting\Enums\NormalBalance;
use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * General ledger for one account: opening balance, every posted line with its source
 * document, and a running balance (computed by a MySQL window function so that pagination
 * keeps correct running balances).
 */
class GeneralLedgerReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(Account $account, string $dateFrom, string $dateTo, ?int $branchId = null, int $page = 1, int $perPage = 100): array
    {
        $account->loadMissing('category');
        $sign = $account->category->normal_balance === NormalBalance::Debit ? 1 : -1;

        $openingNet = (string) LedgerQuery::lines($branchId)
            ->where('l.account_id', $account->id)
            ->where('l.entry_date', '<', $dateFrom)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS net')
            ->value('net');
        $opening = Decimal::money($openingNet)->multipliedBy($sign);

        $movements = LedgerQuery::lines($branchId)
            ->where('l.account_id', $account->id)
            ->whereBetween('l.entry_date', [$dateFrom, $dateTo])
            ->selectRaw('l.entry_date, e.entry_number, e.journal_source, e.source_type, e.source_reference, e.narration, l.description, l.debit, l.credit')
            ->selectRaw('SUM(l.debit - l.credit) OVER (ORDER BY l.entry_date, l.journal_entry_id, l.line_number) AS running_net')
            ->orderBy('l.entry_date')->orderBy('l.journal_entry_id')->orderBy('l.line_number');

        $total = (int) DB::query()->fromSub($movements, 'm')->count();
        $rows = DB::query()->fromSub($movements, 'm')->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $totals = LedgerQuery::lines($branchId)
            ->where('l.account_id', $account->id)
            ->whereBetween('l.entry_date', [$dateFrom, $dateTo])
            ->selectRaw('COALESCE(SUM(l.debit), 0) AS debit, COALESCE(SUM(l.credit), 0) AS credit')
            ->first();

        $closing = $opening->plus(Decimal::of($totals->debit)->minus($totals->credit)->multipliedBy($sign));

        return [
            'account' => ['code' => $account->code, 'name' => $account->name, 'normal_balance' => $account->category->normal_balance->value],
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'opening_balance' => (string) Decimal::money($opening),
            'lines' => $rows->map(fn ($row): array => [
                'entry_date' => $row->entry_date,
                'entry_number' => $row->entry_number,
                'journal_source' => $row->journal_source,
                'source_type' => $row->source_type,
                'source_reference' => $row->source_reference,
                'description' => $row->description ?? $row->narration,
                'debit' => (string) Decimal::money($row->debit),
                'credit' => (string) Decimal::money($row->credit),
                'running_balance' => (string) Decimal::money($opening->plus(Decimal::of($row->running_net)->multipliedBy($sign))),
            ])->all(),
            'total_debit' => (string) Decimal::money($totals->debit),
            'total_credit' => (string) Decimal::money($totals->credit),
            'closing_balance' => (string) Decimal::money($closing),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ];
    }
}
