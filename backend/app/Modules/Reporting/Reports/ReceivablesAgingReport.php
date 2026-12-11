<?php

namespace App\Modules\Reporting\Reports;

use Illuminate\Support\Facades\DB;

/**
 * Accounts receivable aging by customer from open posted invoices (balance_due > 0),
 * bucketed by days past due at the given date. Unallocated receipts appear as credits.
 */
class ReceivablesAgingReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $asOf, ?int $salesRepresentativeId = null): array
    {
        $rows = DB::table('sales_invoices as i')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->where('i.status', 'posted')
            ->where('i.balance_due', '>', 0)
            ->where('i.invoice_date', '<=', $asOf)
            ->when($salesRepresentativeId, fn ($q, $id) => $q->where('i.sales_representative_id', $id))
            ->groupBy('c.id', 'c.ulid', 'c.code', 'c.name', 'c.credit_limit')
            ->orderBy('c.code')
            ->selectRaw('c.ulid AS customer_id, c.code, c.name, c.credit_limit, SUM(i.balance_due) AS total_due')
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) <= 0 THEN i.balance_due ELSE 0 END) AS not_due', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) BETWEEN 1 AND 30 THEN i.balance_due ELSE 0 END) AS days_1_30', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) BETWEEN 31 AND 60 THEN i.balance_due ELSE 0 END) AS days_31_60', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) BETWEEN 61 AND 90 THEN i.balance_due ELSE 0 END) AS days_61_90', [$asOf])
            ->selectRaw('SUM(CASE WHEN DATEDIFF(?, i.due_date) > 90 THEN i.balance_due ELSE 0 END) AS days_over_90', [$asOf])
            ->get();

        $advances = DB::table('customer_receipts')
            ->where('status', 'posted')
            ->where('unallocated_amount', '>', 0)
            ->where('receipt_date', '<=', $asOf)
            ->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(unallocated_amount) AS unallocated')
            ->pluck('unallocated', 'customer_id');

        return ['as_of' => $asOf, 'rows' => $rows, 'unallocated_receipts_by_customer_id' => $advances];
    }
}
