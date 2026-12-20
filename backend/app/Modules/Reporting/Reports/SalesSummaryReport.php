<?php

namespace App\Modules\Reporting\Reports;

use App\Modules\Reporting\Analytics\Sales\SalesFacts;
use Illuminate\Support\Facades\DB;

/**
 * Sales summary from posted invoices less posted sales returns, grouped by representative,
 * customer, route, origin or day. A return counts on its return date, so a period can be
 * negative. A return without an invoice counts as a credit sale and has no route.
 * Web ERP and mobile app documents are included alike.
 * For financial totals use the Profit and Loss statement, which reads the ledger.
 * Cost and gross margin are added only for users who may see costs (see CostVisibility).
 */
class SalesSummaryReport
{
    private const GROUPS = [
        'sales_representative' => ['sr.code', 'sr.name'],
        'customer' => ['c.code', 'c.name'],
        'route' => ['r.code', 'r.name'],
        'origin' => ['d.origin', 'd.origin'],
        'day' => ['d.doc_date', 'd.doc_date'],
    ];

    /**
     * @param  array{date_from: string, date_to: string, group_by: string, sales_representative_id?: int|null, customer_id?: int|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function generate(array $filters, bool $withCost): array
    {
        [$keyColumn, $labelColumn] = self::GROUPS[$filters['group_by']];

        $rows = DB::query()
            ->fromSub(SalesFacts::documents(), 'd')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->leftJoin('sales_routes as r', 'r.id', '=', 'd.sales_route_id')
            ->whereBetween('d.doc_date', [$filters['date_from'], $filters['date_to']])
            // Zero is a real filter: it matches nothing.
            ->when(isset($filters['sales_representative_id']), fn ($q) => $q->where('d.sales_representative_id', $filters['sales_representative_id']))
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('d.customer_id', $id))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('d.branch_id', $id))
            ->groupBy($keyColumn, $labelColumn)
            ->orderBy($keyColumn)
            ->selectRaw("{$keyColumn} AS group_key, {$labelColumn} AS group_label")
            ->selectRaw('SUM(d.invoice_count) AS invoice_count')
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'cash' THEN d.grand_total ELSE 0 END) AS cash_sales")
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'credit' THEN d.grand_total ELSE 0 END) AS credit_sales")
            ->selectRaw('SUM(d.net_total) AS net_sales, SUM(d.tax_total) AS tax, SUM(d.grand_total) AS gross_sales')
            ->when($withCost, fn ($q) => $q->selectRaw('SUM(d.cost_total) AS cost, SUM(d.net_total) - SUM(d.cost_total) AS gross_margin'))
            ->selectRaw('SUM(d.balance_due) AS outstanding, SUM(d.returns_total) AS returns_total')
            ->get()
            // MySQL returns SUM() of an integer as a decimal string.
            ->each(fn (object $row) => $row->invoice_count = (int) $row->invoice_count);

        return ['filters' => $filters, 'rows' => $rows];
    }
}
