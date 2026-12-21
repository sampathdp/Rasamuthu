<?php

namespace App\Modules\Reporting\Reports;

use App\Modules\Core\Support\BranchAccess;
use Illuminate\Support\Facades\DB;

/**
 * Accounts receivable aging by customer from open posted invoices (balance_due > 0),
 * bucketed by days past due at the given date. Unallocated receipts appear as credits.
 *
 * Customer opening balances have no invoice, so they are not aged: each row carries them in
 * "opening_balance" (one record, less what receipts have paid of it), and "total_due" is the
 * aged invoice balance plus the opening balance.
 */
class ReceivablesAgingReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $asOf, ?int $salesRepresentativeId = null): array
    {
        $branchId = BranchAccess::lockedBranchId();

        $invoiceRows = DB::table('sales_invoices as i')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->where('i.status', 'posted')
            ->when($branchId !== null, fn ($q) => $q->where('i.branch_id', $branchId))
            ->where('i.balance_due', '>', 0)
            ->where('i.invoice_date', '<=', $asOf)
            ->when($salesRepresentativeId !== null, fn ($q) => $q->where('i.sales_representative_id', $salesRepresentativeId))
            ->groupBy('c.id', 'c.ulid', 'c.code', 'c.name', 'c.credit_limit')
            ->orderBy('c.code')
            ->selectRaw('c.ulid AS customer_id, c.code, c.name, c.credit_limit, SUM(i.balance_due) AS invoice_due')
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) <= 0 THEN i.balance_due ELSE 0 END) AS not_due', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) BETWEEN 1 AND 30 THEN i.balance_due ELSE 0 END) AS days_1_30', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) BETWEEN 31 AND 60 THEN i.balance_due ELSE 0 END) AS days_31_60', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) BETWEEN 61 AND 90 THEN i.balance_due ELSE 0 END) AS days_61_90', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) > 90 THEN i.balance_due ELSE 0 END) AS days_over_90', [$asOf])
            ->get()
            ->keyBy('customer_id');

        $openingRows = DB::table('customer_ledger_entries as l')
            ->join('customers as c', 'c.id', '=', 'l.customer_id')
            ->where('l.document_type', 'customer_opening_balance')
            ->when($branchId !== null, fn ($q) => $q->where('c.branch_id', $branchId))
            ->where('l.entry_date', '<=', $asOf)
            ->when($salesRepresentativeId !== null, fn ($q) => $q->where('l.sales_representative_id', $salesRepresentativeId))
            ->groupBy('c.ulid', 'c.code', 'c.name', 'c.credit_limit')
            ->selectRaw('c.ulid AS customer_id, c.code, c.name, c.credit_limit, SUM(l.debit - l.credit) AS opening_balance')
            ->get()
            ->keyBy('customer_id');

        // What receipts paid of the opening balance by this date; the rest is the one open record.
        $openingPaid = DB::table('customer_receipts as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.status', 'posted')
            ->where('r.opening_allocated_amount', '>', 0)
            ->where('r.receipt_date', '<=', $asOf)
            ->groupBy('c.ulid')
            ->selectRaw('c.ulid AS customer_ulid, SUM(r.opening_allocated_amount) AS paid')
            ->pluck('paid', 'customer_ulid');

        $rows = $invoiceRows->keys()->merge($openingRows->keys())->unique()->map(function (string $customerId) use ($invoiceRows, $openingRows, $openingPaid): object {
            $invoice = $invoiceRows->get($customerId);
            $opening = $openingRows->get($customerId);
            $base = $invoice ?? $opening;
            $invoiceDue = (float) ($invoice->invoice_due ?? 0);
            $openingBalance = (float) ($opening->opening_balance ?? 0);
            if ($openingBalance > 0) {
                $openingBalance = max($openingBalance - (float) ($openingPaid[$customerId] ?? 0), 0);
            }

            return (object) [
                'customer_id' => $customerId,
                'code' => $base->code,
                'name' => $base->name,
                'credit_limit' => $base->credit_limit,
                'total_due' => number_format($invoiceDue + $openingBalance, 2, '.', ''),
                'opening_balance' => number_format($openingBalance, 2, '.', ''),
                'not_due' => $invoice->not_due ?? '0.00',
                'days_1_30' => $invoice->days_1_30 ?? '0.00',
                'days_31_60' => $invoice->days_31_60 ?? '0.00',
                'days_61_90' => $invoice->days_61_90 ?? '0.00',
                'days_over_90' => $invoice->days_over_90 ?? '0.00',
            ];
        })->sortBy('code')->values();

        // Keyed by customer ulid, like the rows, so a client can match them to a row.
        $advances = DB::table('customer_receipts as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.status', 'posted')
            ->when($branchId !== null, fn ($q) => $q->where('r.branch_id', $branchId))
            ->where('r.unallocated_amount', '>', 0)
            ->where('r.receipt_date', '<=', $asOf)
            // A representative must not learn about advances of customers outside their report.
            ->when($salesRepresentativeId !== null, fn ($q) => $q->whereIn('c.ulid', $rows->pluck('customer_id')))
            ->groupBy('c.ulid')
            ->selectRaw('c.ulid AS customer_ulid, SUM(r.unallocated_amount) AS unallocated')
            ->pluck('unallocated', 'customer_ulid');

        return ['as_of' => $asOf, 'rows' => $rows, 'unallocated_receipts_by_customer_id' => $advances];
    }
}
