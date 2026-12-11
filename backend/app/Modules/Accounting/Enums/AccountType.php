<?php

namespace App\Modules\Accounting\Enums;

enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Income = 'income';
    case CostOfSales = 'cost_of_sales';
    case Expense = 'expense';

    public function normalBalance(): NormalBalance
    {
        return match ($this) {
            self::Asset, self::CostOfSales, self::Expense => NormalBalance::Debit,
            self::Liability, self::Equity, self::Income => NormalBalance::Credit,
        };
    }

    public function isProfitAndLoss(): bool
    {
        return in_array($this, [self::Income, self::CostOfSales, self::Expense], true);
    }
}
