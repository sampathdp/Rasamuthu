<?php

namespace App\Modules\Reporting\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sales summary from posted invoices less posted sales returns, grouped by representative,
 * customer, route, origin or day. A return counts on its return date, so a period can be
 * negative. A return without an invoice counts as a credit sale and has no route.
 * Web ERP and mobile app documents are included alike.
 * For financial totals use the Profit and Loss statement, which reads the ledger.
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
    public function generate(array $filters): array
    {
        [$keyColumn, $labelColumn] = self::GROUPS[$filters['group_by']];

        $rows = DB::query()
            ->fromSub($this->invoices()->unionAll($this->returns()), 'd')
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
            ->selectRaw('SUM(d.cost_total) AS cost, SUM(d.net_total) - SUM(d.cost_total) AS gross_margin, SUM(d.balance_due) AS outstanding')
            ->selectRaw('SUM(d.returns_total) AS returns_total')
            ->get()
            // MySQL returns SUM() of an integer as a decimal string.
            ->each(fn (object $row) => $row->invoice_count = (int) $row->invoice_count);

        return ['filters' => $filters, 'rows' => $rows];
    }

    private function invoices(): Builder
    {
        return DB::table('sales_invoices as i')
            ->where('i.status', 'posted')
            ->selectRaw('i.invoice_date AS doc_date, i.sales_representative_id, i.customer_id, i.sales_route_id, i.branch_id')
            ->selectRaw('i.origin, i.sale_type, 1 AS invoice_count, i.net_total, i.tax_total, i.grand_total, i.cost_total, i.balance_due')
            ->selectRaw('0 AS returns_total');
    }

    /**
     * Returns as negative amounts, in the same column order as invoices(). They do not change
     * "outstanding": posting a return already reduces the invoice balance.
     */
    private function returns(): Builder
    {
        return DB::table('sales_returns as sr_doc')
            ->leftJoin('sales_invoices as si', 'si.id', '=', 'sr_doc.sales_invoice_id')
            ->where('sr_doc.status', 'posted')
            ->selectRaw('sr_doc.return_date AS doc_date, sr_doc.sales_representative_id, sr_doc.customer_id, si.sales_route_id, sr_doc.branch_id')
            ->selectRaw("COALESCE(si.origin, sr_doc.origin) AS origin, COALESCE(si.sale_type, 'credit') AS sale_type, 0 AS invoice_count")
            ->selectRaw('-sr_doc.net_total, -sr_doc.tax_total, -sr_doc.grand_total, -sr_doc.cost_total, 0 AS balance_due')
            ->selectRaw('sr_doc.grand_total AS returns_total');
    }
}
