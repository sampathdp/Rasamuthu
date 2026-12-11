<?php

namespace App\Modules\Accounting\Enums;

/**
 * Logical accounts used by automatic posting rules. Each key maps to a configurable GL
 * account in account_mappings, so posting code never hard-codes account numbers.
 */
enum AccountMappingKey: string
{
    case AccountsReceivable = 'accounts_receivable';
    case AccountsPayable = 'accounts_payable';
    case GoodsReceivedNotInvoiced = 'goods_received_not_invoiced';
    case Inventory = 'inventory';
    case SalesRevenue = 'sales_revenue';
    case SalesDiscounts = 'sales_discounts';
    case SalesReturns = 'sales_returns';
    case CostOfGoodsSold = 'cost_of_goods_sold';
    case FreeIssueExpense = 'free_issue_expense';
    case InventoryAdjustment = 'inventory_adjustment';
    case DamagedStockExpense = 'damaged_stock_expense';
    case CustomerAdvances = 'customer_advances';
    case SupplierAdvances = 'supplier_advances';
    case OpeningBalanceEquity = 'opening_balance_equity';
    case RetainedEarnings = 'retained_earnings';
    case RoundingDifference = 'rounding_difference';
    case UndepositedCheques = 'undeposited_cheques';
    case WorkInProgress = 'work_in_progress';
    case ProductionVariance = 'production_variance';
    case SalariesExpense = 'salaries_expense';
    case SalariesPayable = 'salaries_payable';
}
