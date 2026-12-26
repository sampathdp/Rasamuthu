<?php

namespace App\Modules\Reporting\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Item-wise sales from posted invoice lines less posted sales return lines, one row per product,
 * best sellers first. Quantities are in the product's base unit and include free issues. A return
 * counts on its return date, so a period can be negative.
 */
class ItemSalesReport
{
    /**
     * @param  array{date_from: string, date_to: string, sales_representative_id?: int|null, customer_id?: int|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function generate(array $filters): array
    {
        $rows = DB::query()
            ->fromSub($this->invoiceLines()->unionAll($this->returnLines()), 'd')
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->join('units_of_measure as u', 'u.id', '=', 'p.base_unit_id')
            ->whereBetween('d.doc_date', [$filters['date_from'], $filters['date_to']])
            // Zero is a real filter: it matches nothing.
            ->when(isset($filters['sales_representative_id']), fn ($q) => $q->where('d.sales_representative_id', $filters['sales_representative_id']))
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('d.customer_id', $id))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('d.branch_id', $id))
            ->groupBy('p.id', 'p.code', 'p.name', 'u.code')
            ->selectRaw('p.code AS product_code, p.name AS product_name, u.code AS unit')
            ->selectRaw('SUM(d.sold_quantity) AS sold_quantity, SUM(d.free_quantity) AS free_quantity')
            ->selectRaw('SUM(d.returned_quantity) AS returned_quantity')
            ->selectRaw('SUM(d.net_amount) AS net_sales, SUM(d.line_total) AS gross_sales, SUM(d.returns_total) AS returns_total, SUM(d.discount_amount) AS discounts')
            ->orderByDesc('gross_sales')
            ->orderBy('p.code')
            ->get();

        return ['filters' => $filters, 'rows' => $rows];
    }

    private function invoiceLines(): Builder
    {
        return DB::table('sales_invoice_items as l')
            ->join('sales_invoices as i', 'i.id', '=', 'l.sales_invoice_id')
            ->where('i.status', 'posted')
            ->selectRaw('i.invoice_date AS doc_date, i.sales_representative_id, i.customer_id, i.branch_id, l.product_id')
            ->selectRaw('l.base_quantity AS sold_quantity, CASE WHEN l.is_free_issue THEN l.base_quantity ELSE 0 END AS free_quantity')
            ->selectRaw('0 AS returned_quantity, l.net_amount, l.line_total, 0 AS returns_total, l.discount_amount');
    }

    /** Returns as negative amounts, in the same column order as invoiceLines(). */
    private function returnLines(): Builder
    {
        return DB::table('sales_return_items as l')
            ->join('sales_returns as r', 'r.id', '=', 'l.sales_return_id')
            ->where('r.status', 'posted')
            ->selectRaw('r.return_date AS doc_date, r.sales_representative_id, r.customer_id, r.branch_id, l.product_id')
            ->selectRaw('0 AS sold_quantity, 0 AS free_quantity')
            ->selectRaw('l.base_quantity AS returned_quantity, -l.net_amount, -l.line_total, l.line_total AS returns_total, 0 AS discount_amount');
    }
}
