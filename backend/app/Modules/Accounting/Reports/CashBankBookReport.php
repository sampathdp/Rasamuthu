<?php

namespace App\Modules\Accounting\Reports;

use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;

/**
 * Cash book, bank book and daily cash summary. Each cash or bank account maps 1:1 to a general
 * ledger account, so the books are that account's ledger (receipts are debits, payments are
 * credits) and agree with the trial balance by construction.
 */
class CashBankBookReport
{
    public function __construct(private readonly GeneralLedgerReport $ledger) {}

    /**
     * Receipts and payments of one cash or bank account with a running balance.
     *
     * @return array<string, mixed>
     */
    public function book(CashBankAccount $account, string $dateFrom, string $dateTo, int $page = 1, int $perPage = 100): array
    {
        $account->loadMissing('glAccount');
        $ledger = $this->ledger->generate($account->glAccount, $dateFrom, $dateTo, (int) $account->branch_id, $page, $perPage);

        return [
            'book' => $account->account_kind === 'bank' ? 'bank' : 'cash',
            'cash_bank_account' => ['id' => $account->ulid, 'code' => $account->code, 'name' => $account->name, 'account_kind' => $account->account_kind],
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'opening_balance' => $ledger['opening_balance'],
            'lines' => array_map(fn (array $l): array => [
                'entry_date' => $l['entry_date'],
                'entry_number' => $l['entry_number'],
                'source' => $l['journal_source'],
                'reference' => $l['source_reference'],
                'description' => $l['description'],
                'receipt' => $l['debit'],
                'payment' => $l['credit'],
                'running_balance' => $l['running_balance'],
            ], $ledger['lines']),
            'total_receipts' => $ledger['total_debit'],
            'total_payments' => $ledger['total_credit'],
            'closing_balance' => $ledger['closing_balance'],
            'pagination' => $ledger['pagination'],
        ];
    }

    /**
     * Every active cash and bank account for one day: opening, receipts, payments and closing,
     * with the day's movement grouped by the kind of document that caused it.
     *
     * @return array<string, mixed>
     */
    public function dailySummary(string $date, ?int $branchId = null): array
    {
        $accounts = CashBankAccount::query()->where('is_active', true)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('account_kind')->orderBy('code')->get();
        $glIds = $accounts->pluck('gl_account_id')->all();

        $opening = LedgerQuery::lines($branchId)->whereIn('l.account_id', $glIds)->where('l.entry_date', '<', $date)
            ->groupBy('l.account_id')->selectRaw('l.account_id, SUM(l.debit - l.credit) AS net')->pluck('net', 'account_id');
        $day = LedgerQuery::lines($branchId)->whereIn('l.account_id', $glIds)->where('l.entry_date', $date)
            ->groupBy('l.account_id', 'e.journal_source')
            ->selectRaw('l.account_id, e.journal_source, SUM(l.debit) AS receipts, SUM(l.credit) AS payments, COUNT(*) AS line_count')
            ->get()->groupBy('account_id');

        $rows = $accounts->map(function (CashBankAccount $a) use ($opening, $day): array {
            $movement = $day->get($a->gl_account_id, collect());
            $receipts = Decimal::money(Decimal::sum($movement->pluck('receipts')));
            $payments = Decimal::money(Decimal::sum($movement->pluck('payments')));
            $open = Decimal::money((string) ($opening[$a->gl_account_id] ?? '0'));

            return [
                'cash_bank_account' => ['id' => $a->ulid, 'code' => $a->code, 'name' => $a->name, 'account_kind' => $a->account_kind],
                'opening_balance' => (string) $open,
                'receipts' => (string) $receipts,
                'payments' => (string) $payments,
                'closing_balance' => (string) Decimal::money($open->plus($receipts)->minus($payments)),
                'by_source' => $movement->map(fn ($m): array => [
                    'source' => $m->journal_source,
                    'receipts' => (string) Decimal::money($m->receipts),
                    'payments' => (string) Decimal::money($m->payments),
                    'lines' => (int) $m->line_count,
                ])->sortBy('source')->values()->all(),
            ];
        })->values();

        $sum = fn (string $key) => (string) Decimal::money(Decimal::sum($rows->pluck($key)));

        return [
            'date' => $date,
            'accounts' => $rows->all(),
            'totals' => [
                'opening_balance' => $sum('opening_balance'),
                'receipts' => $sum('receipts'),
                'payments' => $sum('payments'),
                'closing_balance' => $sum('closing_balance'),
            ],
        ];
    }
}
