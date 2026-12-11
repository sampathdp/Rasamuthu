<?php

namespace App\Modules\Accounting\Reports;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;

/**
 * Balance sheet as at a date: cumulative balances of asset, liability and equity accounts.
 * Profit not yet transferred to retained earnings by a year-end closing entry is shown as
 * "unappropriated earnings" (cumulative income - cost of sales - expenses), so the
 * statement balances whether or not year-end closing has been run.
 */
class BalanceSheetReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $asOf, ?int $branchId = null): array
    {
        $rows = LedgerQuery::lines($branchId)
            ->where('l.entry_date', '<=', $asOf)
            ->join('account_groups as g', 'g.id', '=', 'a.account_group_id')
            ->groupBy('a.id', 'a.code', 'a.name', 'c.account_type', 'g.name')
            ->orderBy('a.code')
            ->selectRaw('a.code, a.name, c.account_type, g.name AS group_name, SUM(l.debit) - SUM(l.credit) AS net')
            ->get();

        $sections = [];
        foreach ([AccountType::Asset, AccountType::Liability, AccountType::Equity] as $type) {
            $sections[$type->value] = ['accounts' => [], 'total' => BigDecimal::zero()];
        }
        $earnings = BigDecimal::zero();

        foreach ($rows as $row) {
            $type = AccountType::from($row->account_type);
            $net = Decimal::of($row->net);

            if ($type->isProfitAndLoss()) {
                $earnings = $earnings->minus($net);

                continue;
            }

            $amount = $type === AccountType::Asset ? $net : $net->negated();
            if ($amount->isZero()) {
                continue;
            }

            $sections[$type->value]['accounts'][] = [
                'account_code' => $row->code,
                'account_name' => $row->name,
                'group' => $row->group_name,
                'amount' => (string) Decimal::money($amount),
            ];
            $sections[$type->value]['total'] = $sections[$type->value]['total']->plus($amount);
        }

        $assets = $sections[AccountType::Asset->value]['total'];
        $liabilities = $sections[AccountType::Liability->value]['total'];
        $equity = $sections[AccountType::Equity->value]['total']->plus($earnings);

        $format = fn (array $section): array => ['accounts' => $section['accounts'], 'total' => (string) Decimal::money($section['total'])];

        return [
            'as_of' => $asOf,
            'assets' => $format($sections[AccountType::Asset->value]),
            'liabilities' => $format($sections[AccountType::Liability->value]),
            'equity' => $format($sections[AccountType::Equity->value]),
            'unappropriated_earnings' => (string) Decimal::money($earnings),
            'total_equity' => (string) Decimal::money($equity),
            'total_liabilities_and_equity' => (string) Decimal::money($liabilities->plus($equity)),
            'is_balanced' => $assets->isEqualTo($liabilities->plus($equity)),
        ];
    }
}
