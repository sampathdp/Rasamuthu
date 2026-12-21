<?php

namespace App\Modules\Reporting\Analytics\Receivables;

use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What customers owe today.
 *
 * "Outstanding" is the balance of the customer sub-ledger, which agrees with the receivables
 * control account: invoices, less receipts and returns, plus opening balances and returned
 * cheques. "Open invoices" are posted invoices with a balance; only they have a due date, so
 * only they can be overdue or aged. Invoice balances are not kept by date, so these reports
 * are always as at today.
 */
final class ReceivableFacts
{
    public static function ledgerBalances(): Builder
    {
        return DB::table('customer_ledger_entries')
            ->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(debit - credit) AS balance')
            // Still open: the opening balance less what receipts paid of it, never below zero.
            ->selectRaw("GREATEST(SUM(CASE WHEN document_type = 'customer_opening_balance' THEN debit - credit ELSE 0 END)
                - COALESCE((SELECT SUM(r.opening_allocated_amount) FROM customer_receipts r WHERE r.customer_id = customer_ledger_entries.customer_id AND r.status = 'posted'), 0), 0)
                + LEAST(SUM(CASE WHEN document_type = 'customer_opening_balance' THEN debit - credit ELSE 0 END), 0) AS opening_balance");
    }

    public static function openInvoices(): Builder
    {
        return DB::table('sales_invoices')->where('status', 'posted')->where('balance_due', '>', 0);
    }

    /**
     * One row per customer who owes, is owed or may buy on credit, filtered. The representative
     * and route are those the customer is assigned to now; the branch is the customer's.
     */
    public static function customers(ReportContext $context): Builder
    {
        $overdue = self::openInvoices()
            ->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(balance_due) AS open_invoices')
            ->selectRaw('SUM(CASE WHEN due_date < ? THEN balance_due ELSE 0 END) AS overdue', [$context->today]);

        $payments = DB::table('customer_receipts')
            ->where('status', 'posted')
            ->groupBy('customer_id')
            ->selectRaw('customer_id, MAX(receipt_date) AS last_payment_date, SUM(unallocated_amount) AS unallocated');

        $query = DB::table('customers as c')
            ->leftJoinSub(self::ledgerBalances(), 'bal', 'bal.customer_id', '=', 'c.id')
            ->leftJoinSub($overdue, 'o', 'o.customer_id', '=', 'c.id')
            ->leftJoinSub($payments, 'pay', 'pay.customer_id', '=', 'c.id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'c.default_sales_representative_id')
            ->leftJoin('sales_routes as rt', 'rt.id', '=', 'c.sales_route_id')
            // A deleted customer stays on the list while money is still open.
            ->where(fn (Builder $q) => $q->whereNull('c.deleted_at')->orWhere('bal.balance', '<>', 0));

        return $context->constrain($query, [
            'branch_id' => 'c.branch_id',
            'sales_representative_id' => 'c.default_sales_representative_id',
            'sales_route_id' => 'c.sales_route_id',
            'customer_id' => 'c.id',
            'customer_category_id' => 'c.customer_category_id',
        ]);
    }

    /** Open invoices of the filtered customers, aliased "i", customers as "c". */
    public static function invoices(ReportContext $context): Builder
    {
        $query = DB::table('sales_invoices as i')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->where('i.status', 'posted');

        return $context->constrain($query, [
            'branch_id' => 'i.branch_id',
            'sales_representative_id' => 'c.default_sales_representative_id',
            'sales_route_id' => 'c.sales_route_id',
            'customer_id' => 'i.customer_id',
            'customer_category_id' => 'c.customer_category_id',
        ]);
    }
}
