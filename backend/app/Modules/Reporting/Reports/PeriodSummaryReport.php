<?php

namespace App\Modules\Reporting\Reports;

use App\Modules\Core\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Posted sales, posted returns and posted customer receipts of a period, one row per day or
 * per month. Sales are the invoiced totals before returns, as in the daily summary, and
 * collections include the automatic receipts of cash sales. Periods with no activity have no row.
 */
class PeriodSummaryReport
{
    /**
     * @return array{date_from: string, date_to: string, group_by: string, totals: array<string, int|string>, rows: list<array<string, int|string>>}
     */
    public function generate(string $dateFrom, string $dateTo, string $groupBy, ?int $branchId, ?int $salesRepresentativeId, ?int $receiptRepresentativeId): array
    {
        $scope = fn (Builder $query, ?int $representativeId): Builder => $query
            ->when($branchId !== null, fn (Builder $q) => $q->where('d.branch_id', $branchId))
            ->when($representativeId !== null, fn (Builder $q) => $q->where('d.sales_representative_id', $representativeId));

        $period = fn (string $column): string => $groupBy === 'month' ? "DATE_FORMAT({$column}, '%Y-%m')" : "DATE_FORMAT({$column}, '%Y-%m-%d')";

        $sales = $scope(DB::table('sales_invoices as d'), $salesRepresentativeId)
            ->where('d.status', 'posted')
            ->whereBetween('d.invoice_date', [$dateFrom, $dateTo])
            ->groupByRaw($period('d.invoice_date'))
            ->selectRaw($period('d.invoice_date').' AS period, COUNT(*) AS invoice_count, SUM(d.grand_total) AS total')
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'cash' THEN d.grand_total ELSE 0 END) AS cash")
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'credit' THEN d.grand_total ELSE 0 END) AS credit")
            ->get()->keyBy('period');

        $returns = $scope(DB::table('sales_returns as d'), $salesRepresentativeId)
            ->where('d.status', 'posted')
            ->whereBetween('d.return_date', [$dateFrom, $dateTo])
            ->groupByRaw($period('d.return_date'))
            ->selectRaw($period('d.return_date').' AS period, COUNT(*) AS return_count, SUM(d.grand_total) AS total')
            ->get()->keyBy('period');

        $receipts = $scope(DB::table('customer_receipts as d'), $receiptRepresentativeId)
            ->where('d.status', 'posted')
            ->whereBetween('d.receipt_date', [$dateFrom, $dateTo])
            ->groupByRaw($period('d.receipt_date'))
            ->selectRaw($period('d.receipt_date').' AS period, COUNT(*) AS receipt_count, SUM(d.total_amount) AS total')
            ->selectRaw('SUM(CASE WHEN d.cash_sale_invoice_id IS NULL THEN d.total_amount ELSE 0 END) AS credit_collections')
            ->get()->keyBy('period');

        $periods = $sales->keys()->merge($returns->keys())->merge($receipts->keys())->unique()->sort()->values();

        $rows = $periods->map(fn (string $key): array => [
            'period' => $key,
            'invoice_count' => (int) ($sales[$key]->invoice_count ?? 0),
            'total_sales' => $this->money($sales[$key]->total ?? null),
            'cash_sales' => $this->money($sales[$key]->cash ?? null),
            'credit_sales' => $this->money($sales[$key]->credit ?? null),
            'return_count' => (int) ($returns[$key]->return_count ?? 0),
            'returns_total' => $this->money($returns[$key]->total ?? null),
            'receipt_count' => (int) ($receipts[$key]->receipt_count ?? 0),
            'total_collections' => $this->money($receipts[$key]->total ?? null),
            'credit_collections' => $this->money($receipts[$key]->credit_collections ?? null),
        ])->all();

        $sum = fn (string $field): string => (string) collect($rows)->reduce(
            fn (string $carry, array $row): string => bcadd($carry, (string) $row[$field], 2),
            '0.00',
        );
        $count = fn (string $field): int => (int) collect($rows)->sum($field);

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'group_by' => $groupBy,
            'totals' => [
                'invoice_count' => $count('invoice_count'),
                'total_sales' => $sum('total_sales'),
                'cash_sales' => $sum('cash_sales'),
                'credit_sales' => $sum('credit_sales'),
                'return_count' => $count('return_count'),
                'returns_total' => $sum('returns_total'),
                'receipt_count' => $count('receipt_count'),
                'total_collections' => $sum('total_collections'),
                'credit_collections' => $sum('credit_collections'),
            ],
            'rows' => $rows,
        ];
    }

    private function money(int|string|null $value): string
    {
        return (string) Decimal::money($value);
    }
}
