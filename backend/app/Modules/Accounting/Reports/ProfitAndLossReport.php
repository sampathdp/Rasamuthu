<?php

namespace App\Modules\Accounting\Reports;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;

/**
 * Profit and loss for a date range, from posted journal lines only.
 *
 *   Revenue (income accounts, credit-normal)
 * - Cost of sales                              = Gross profit
 * - Expenses                                   = Net profit
 */
class ProfitAndLossReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $dateFrom, string $dateTo, ?int $branchId = null): array
    {
        $rows = LedgerQuery::excludingClosing(LedgerQuery::lines($branchId))
            ->whereBetween('l.entry_date', [$dateFrom, $dateTo])
            ->whereIn('c.account_type', [AccountType::Income->value, AccountType::CostOfSales->value, AccountType::Expense->value])
            ->join('account_groups as g', 'g.id', '=', 'a.account_group_id')
            ->groupBy('a.id', 'a.code', 'a.name', 'c.account_type', 'g.name')
            ->orderBy('a.code')
            ->selectRaw('a.code, a.name, c.account_type, g.name AS group_name, SUM(l.debit) AS debit, SUM(l.credit) AS credit')
            ->get();

        $sections = [
            AccountType::Income->value => ['accounts' => [], 'total' => BigDecimal::zero()],
            AccountType::CostOfSales->value => ['accounts' => [], 'total' => BigDecimal::zero()],
            AccountType::Expense->value => ['accounts' => [], 'total' => BigDecimal::zero()],
        ];

        foreach ($rows as $row) {
            $type = AccountType::from($row->account_type);
            $amount = $type === AccountType::Income
                ? Decimal::of($row->credit)->minus($row->debit)
                : Decimal::of($row->debit)->minus($row->credit);

            $sections[$type->value]['accounts'][] = [
                'account_code' => $row->code,
                'account_name' => $row->name,
                'group' => $row->group_name,
                'amount' => (string) Decimal::money($amount),
            ];
            $sections[$type->value]['total'] = $sections[$type->value]['total']->plus($amount);
        }

        $revenue = $sections[AccountType::Income->value]['total'];
        $costOfSales = $sections[AccountType::CostOfSales->value]['total'];
        $expenses = $sections[AccountType::Expense->value]['total'];
        $grossProfit = $revenue->minus($costOfSales);

        $format = fn (array $section): array => [
            'accounts' => $section['accounts'],
            'total' => (string) Decimal::money($section['total']),
        ];

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'revenue' => $format($sections[AccountType::Income->value]),
            'cost_of_sales' => $format($sections[AccountType::CostOfSales->value]),
            'gross_profit' => (string) Decimal::money($grossProfit),
            'expenses' => $format($sections[AccountType::Expense->value]),
            'net_profit' => (string) Decimal::money($grossProfit->minus($expenses)),
        ];
    }
}
