<?php

namespace App\Modules\Reporting\Reports;

use App\Modules\Core\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One business day: posted sales (cash and credit), posted returns and posted customer receipts.
 * Sales are the invoiced totals, before returns. Collections include the automatic receipts of
 * cash sales, so "credit_collections" is the money taken against everything else.
 */
class DailySummaryReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $date, ?int $branchId, ?int $salesRepresentativeId, ?int $receiptRepresentativeId): array
    {
        $scope = fn (Builder $query, ?int $representativeId): Builder => $query
            ->when($branchId !== null, fn (Builder $q) => $q->where('d.branch_id', $branchId))
            ->when($representativeId !== null, fn (Builder $q) => $q->where('d.sales_representative_id', $representativeId));

        $sales = $scope(DB::table('sales_invoices as d'), $salesRepresentativeId)
            ->where('d.status', 'posted')
            ->where('d.invoice_date', $date)
            ->selectRaw('COUNT(*) AS invoice_count, SUM(d.grand_total) AS total')
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'cash' THEN d.grand_total ELSE 0 END) AS cash")
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'credit' THEN d.grand_total ELSE 0 END) AS credit")
            ->first();

        $returns = $scope(DB::table('sales_returns as d'), $salesRepresentativeId)
            ->where('d.status', 'posted')
            ->where('d.return_date', $date)
            ->selectRaw('COUNT(*) AS return_count, SUM(d.grand_total) AS total')
            ->first();

        $receipts = $scope(DB::table('customer_receipts as d'), $receiptRepresentativeId)
            ->where('d.status', 'posted')
            ->where('d.receipt_date', $date);

        $collections = $receipts->clone()
            ->selectRaw('COUNT(*) AS receipt_count, SUM(d.total_amount) AS total')
            ->selectRaw('SUM(CASE WHEN d.cash_sale_invoice_id IS NULL THEN d.total_amount ELSE 0 END) AS credit_collections')
            ->first();

        $methods = $receipts->clone()
            ->join('customer_receipt_payments as p', 'p.customer_receipt_id', '=', 'd.id')
            ->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->groupBy('m.id', 'm.name')
            ->orderBy('m.name')
            ->selectRaw('m.name, SUM(p.amount) AS total')
            ->get()
            ->map(fn (object $row): array => ['name' => $row->name, 'total' => $this->money($row->total)]);

        return [
            'date' => $date,
            'invoice_count' => (int) $sales->invoice_count,
            'total_sales' => $this->money($sales->total),
            'cash_sales' => $this->money($sales->cash),
            'credit_sales' => $this->money($sales->credit),
            'return_count' => (int) $returns->return_count,
            'returns_total' => $this->money($returns->total),
            'receipt_count' => (int) $collections->receipt_count,
            'total_collections' => $this->money($collections->total),
            'credit_collections' => $this->money($collections->credit_collections),
            'collections_by_method' => $methods,
        ];
    }

    private function money(int|string|null $value): string
    {
        return (string) Decimal::money($value);
    }
}
