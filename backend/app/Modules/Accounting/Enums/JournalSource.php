<?php

namespace App\Modules\Accounting\Enums;

enum JournalSource: string
{
    case Manual = 'manual';
    case OpeningBalance = 'opening_balance';
    case SalesInvoice = 'sales_invoice';
    case SalesReturn = 'sales_return';
    case CustomerCreditNote = 'customer_credit_note';
    case CustomerReceipt = 'customer_receipt';
    case GoodsReceipt = 'goods_receipt';
    case PurchaseInvoice = 'purchase_invoice';
    case PurchaseReturn = 'purchase_return';
    case SupplierPayment = 'supplier_payment';
    case Expense = 'expense';
    case BankTransaction = 'bank_transaction';
    case InventoryAdjustment = 'inventory_adjustment';
    case StockTransfer = 'stock_transfer';
    case Tax = 'tax';
    case Manufacturing = 'manufacturing';
    case Payroll = 'payroll';
    case Reversal = 'reversal';
    case PeriodClosing = 'period_closing';
}
