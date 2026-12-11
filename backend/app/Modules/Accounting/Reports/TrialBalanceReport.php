<?php

namespace App\Modules\Accounting\Reports;

use App\Modules\Accounting\Enums\NormalBalance;
use App\Modules\Core\Support\Decimal;

/**
 * Trial balance: per account opening balance (before date_from), period debits/credits and
 * closing balance, shown in debit/credit columns. Total closing debits = total closing
 * credits whenever the ledger is consistent (guaranteed by the posting service).
 */
class TrialBalanceReport
{
    /**
     * @return array{date_from: string|null, date_to: string, rows: list<array<string, mixed>>, totals: array<string, string>, is_balanced: bool}
     */
    public function generate(string $dateTo, ?string $dateFrom = null, ?int $branchId = null, bool $includeZeroBalances = false): array
    {
        $from = $dateFrom ?? '0001-01-01';

        $rows = LedgerQuery::lines($branchId)
            ->where('l.entry_date', '<=', $dateTo)
            ->groupBy('a.id', 'a.code', 'a.name', 'c.account_type', 'c.normal_balance')
            ->orderBy('a.code')
            ->selectRaw('a.code, a.name, c.account_type, c.normal_balance')
            ->selectRaw('SUM(CASE WHEN l.entry_date < ? THEN l.debit - l.credit ELSE 0 END) AS opening_net', [$from])
            ->selectRaw('SUM(CASE WHEN l.entry_date >= ? THEN l.debit ELSE 0 END) AS period_debit', [$from])
            ->selectRaw('SUM(CASE WHEN l.entry_date >= ? THEN l.credit ELSE 0 END) AS period_credit', [$from])
            ->get();

        $totals = ['opening_debit' => '0', 'opening_credit' => '0', 'period_debit' => '0', 'period_credit' => '0', 'closing_debit' => '0', 'closing_credit' => '0'];
        $result = [];

        foreach ($rows as $row) {
            $opening = Decimal::money($row->opening_net);
            $closing = $opening->plus($row->period_debit)->minus($row->period_credit);

            $line = [
                'account_code' => $row->code,
                'account_name' => $row->name,
                'account_type' => $row->account_type,
                'normal_balance' => $row->normal_balance,
                'opening_debit' => (string) Decimal::money($opening->isPositive() ? $opening : 0),
                'opening_credit' => (string) Decimal::money($opening->isNegative() ? $opening->negated() : 0),
                'period_debit' => (string) Decimal::money($row->period_debit),
                'period_credit' => (string) Decimal::money($row->period_credit),
                'closing_debit' => (string) Decimal::money($closing->isPositive() ? $closing : 0),
                'closing_credit' => (string) Decimal::money($closing->isNegative() ? $closing->negated() : 0),
                'closing_balance' => (string) Decimal::money($row->normal_balance === NormalBalance::Debit->value ? $closing : $closing->negated()),
            ];

            if (! $includeZeroBalances && $closing->isZero() && Decimal::of($row->period_debit)->isZero() && Decimal::of($row->period_credit)->isZero()) {
                continue;
            }

            foreach (array_keys($totals) as $key) {
                $totals[$key] = (string) Decimal::money(Decimal::of($totals[$key])->plus($line[$key]));
            }
            $result[] = $line;
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'rows' => $result,
            'totals' => $totals,
            'is_balanced' => Decimal::equals($totals['closing_debit'], $totals['closing_credit'])
                && Decimal::equals($totals['period_debit'], $totals['period_credit']),
        ];
    }
}
