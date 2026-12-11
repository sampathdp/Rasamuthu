<?php

namespace App\Modules\Reporting\Reports;

use Illuminate\Support\Facades\DB;

/**
 * Sales summary from posted invoices, grouped by representative, customer, route, origin or
 * day. Invoices from the web ERP and the mobile app are included alike (one table).
 * For financial totals use the Profit and Loss statement, which reads the ledger.
 */
class SalesSummaryReport
{
    private const GROUPS = [
        'sales_representative' => ['sr.code', 'sr.name'],
        'customer' => ['c.code', 'c.name'],
        'route' => ['r.code', 'r.name'],
        'origin' => ['i.origin', 'i.origin'],
        'day' => ['i.invoice_date', 'i.invoice_date'],
    ];

    /**
     * @param  array{date_from: string, date_to: string, group_by: string, sales_representative_id?: int|null, customer_id?: int|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function generate(array $filters): array
    {
        [$keyColumn, $labelColumn] = self::GROUPS[$filters['group_by']];

        $rows = DB::table('sales_invoices as i')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'i.sales_representative_id')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->leftJoin('sales_routes as r', 'r.id', '=', 'i.sales_route_id')
            ->whereIn('i.status', ['posted'])
            ->whereBetween('i.invoice_date', [$filters['date_from'], $filters['date_to']])
            ->when($filters['sales_representative_id'] ?? null, fn ($q, $id) => $q->where('i.sales_representative_id', $id))
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('i.customer_id', $id))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('i.branch_id', $id))
            ->groupBy($keyColumn, $labelColumn)
            ->orderBy($keyColumn)
            ->selectRaw("{$keyColumn} AS group_key, {$labelColumn} AS group_label")
            ->selectRaw('COUNT(*) AS invoice_count')
            ->selectRaw("SUM(CASE WHEN i.sale_type = 'cash' THEN i.grand_total ELSE 0 END) AS cash_sales")
            ->selectRaw("SUM(CASE WHEN i.sale_type = 'credit' THEN i.grand_total ELSE 0 END) AS credit_sales")
            ->selectRaw('SUM(i.net_total) AS net_sales, SUM(i.tax_total) AS tax, SUM(i.grand_total) AS gross_sales')
            ->selectRaw('SUM(i.cost_total) AS cost, SUM(i.net_total) - SUM(i.cost_total) AS gross_margin, SUM(i.balance_due) AS outstanding')
            ->get();

        return ['filters' => $filters, 'rows' => $rows];
    }
}
