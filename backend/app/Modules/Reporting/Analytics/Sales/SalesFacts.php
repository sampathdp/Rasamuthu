<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Core\Support\Decimal;
use App\Modules\Reporting\Engine\ReportContext;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one definition of "sales" for reporting: posted invoices and posted sales returns.
 * Drafts, cancelled drafts and reversed invoices are never included. An invoice counts on its
 * invoice date and a return on its return date, so a period can be negative. A return without
 * an invoice counts as a credit sale and has no route. Returns are negative in net_total,
 * tax_total, grand_total and cost_total, and positive in return_net and returns_total.
 */
final class SalesFacts
{
    /** Filters that can be applied to the documents: filter name => column. */
    private const DOCUMENT_FILTERS = [
        'branch_id' => 'd.branch_id',
        'sales_representative_id' => 'd.sales_representative_id',
        'sales_route_id' => 'd.sales_route_id',
        'customer_id' => 'd.customer_id',
        'customer_category_id' => 'c.customer_category_id',
        'sale_type' => 'd.sale_type',
    ];

    /** One row per posted invoice or return. */
    public static function documents(): Builder
    {
        $invoices = DB::table('sales_invoices as i')
            ->where('i.status', 'posted')
            ->selectRaw('i.invoice_date AS doc_date, i.sales_representative_id, i.customer_id, i.sales_route_id, i.branch_id')
            ->selectRaw('i.origin, i.sale_type, 1 AS invoice_count, i.net_total, i.tax_total, i.grand_total, i.cost_total, i.balance_due')
            ->selectRaw('0 AS returns_total, 0 AS return_net, i.gross_total, i.line_discount_total + i.invoice_discount_amount AS discount_total, i.grand_total AS invoiced_total');

        // Returns do not change balance_due: posting a return already reduces the invoice balance.
        $returns = DB::table('sales_returns as sr_doc')
            ->leftJoin('sales_invoices as si', 'si.id', '=', 'sr_doc.sales_invoice_id')
            ->where('sr_doc.status', 'posted')
            ->selectRaw('sr_doc.return_date AS doc_date, sr_doc.sales_representative_id, sr_doc.customer_id, si.sales_route_id, sr_doc.branch_id')
            ->selectRaw("COALESCE(si.origin, sr_doc.origin) AS origin, COALESCE(si.sale_type, 'credit') AS sale_type, 0 AS invoice_count")
            ->selectRaw('-sr_doc.net_total, -sr_doc.tax_total, -sr_doc.grand_total, -sr_doc.cost_total, 0 AS balance_due')
            ->selectRaw('sr_doc.grand_total AS returns_total, sr_doc.net_total AS return_net, 0 AS gross_total, 0 AS discount_total, 0 AS invoiced_total');

        return $invoices->unionAll($returns);
    }

    /** documents() of the period with the filters of the request applied, aliased "d", customers as "c". */
    public static function filtered(ReportContext $context): Builder
    {
        $query = DB::query()->fromSub(self::documents(), 'd')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->whereBetween('d.doc_date', [$context->from(), $context->to()]);

        return $context->constrain($query, self::DOCUMENT_FILTERS);
    }

    /** Selects the sales measures, for a grouped or a total query over filtered(). */
    public static function selectMeasures(Builder $query): Builder
    {
        return $query
            ->selectRaw('COALESCE(SUM(d.invoice_count), 0) AS invoice_count')
            ->selectRaw('COUNT(DISTINCT CASE WHEN d.invoice_count = 1 THEN d.customer_id END) AS customer_count')
            ->selectRaw('COALESCE(SUM(d.gross_total), 0) AS gross_sales, COALESCE(SUM(d.discount_total), 0) AS discounts')
            ->selectRaw('COALESCE(SUM(d.invoiced_total), 0) AS invoiced_total, COALESCE(SUM(d.returns_total), 0) AS returns_total')
            ->selectRaw('COALESCE(SUM(d.net_total), 0) AS net_sales, COALESCE(SUM(d.tax_total), 0) AS tax, COALESCE(SUM(d.grand_total), 0) AS total_incl_tax')
            ->selectRaw("COALESCE(SUM(CASE WHEN d.sale_type = 'cash' THEN d.grand_total ELSE 0 END), 0) AS cash_sales")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.sale_type = 'credit' THEN d.grand_total ELSE 0 END), 0) AS credit_sales")
            ->selectRaw('COALESCE(SUM(d.cost_total), 0) AS cost, COALESCE(SUM(d.net_total) - SUM(d.cost_total), 0) AS gross_margin')
            ->selectRaw('SUM(d.invoiced_total) / NULLIF(SUM(d.invoice_count), 0) AS average_invoice')
            ->selectRaw('MAX(CASE WHEN d.invoice_count = 1 THEN d.doc_date END) AS last_sale_date');
    }

    /**
     * The measures of the whole filtered period.
     *
     * @return array<string, string|int>
     */
    public static function totals(ReportContext $context): array
    {
        $row = (array) self::selectMeasures(self::filtered($context))->first();

        $totals = [];
        foreach (['gross_sales', 'discounts', 'invoiced_total', 'returns_total', 'net_sales', 'tax', 'total_incl_tax', 'cash_sales', 'credit_sales', 'cost', 'gross_margin'] as $key) {
            $totals[$key] = (string) Decimal::money((string) $row[$key]);
        }
        $totals['invoice_count'] = (int) $row['invoice_count'];
        $totals['customer_count'] = (int) $row['customer_count'];
        $totals['average_invoice'] = $totals['invoice_count'] === 0
            ? '0.00'
            : (string) Decimal::of($totals['invoiced_total'])->dividedBy($totals['invoice_count'], 2, RoundingMode::HalfUp);

        return $totals;
    }

    /**
     * One row per posted invoice line or return line, aliased "d". Quantities are in the base
     * unit of the product and sold quantities include free issues. Amounts exclude tax in
     * net_amount and return_net.
     */
    public static function lines(ReportContext $context): Builder
    {
        $invoiceLines = DB::table('sales_invoice_items as l')
            ->join('sales_invoices as i', 'i.id', '=', 'l.sales_invoice_id')
            ->where('i.status', 'posted')
            ->selectRaw('i.invoice_date AS doc_date, i.sales_representative_id, i.customer_id, i.sales_route_id, i.branch_id, l.product_id')
            ->selectRaw('l.base_quantity AS sold_quantity, CASE WHEN l.is_free_issue THEN l.base_quantity ELSE 0 END AS free_quantity, 0 AS returned_quantity')
            ->selectRaw('l.gross_amount, l.discount_amount, l.net_amount, 0 AS return_net');

        $returnLines = DB::table('sales_return_items as l')
            ->join('sales_returns as r', 'r.id', '=', 'l.sales_return_id')
            ->leftJoin('sales_invoices as si', 'si.id', '=', 'r.sales_invoice_id')
            ->where('r.status', 'posted')
            ->selectRaw('r.return_date AS doc_date, r.sales_representative_id, r.customer_id, si.sales_route_id, r.branch_id, l.product_id')
            ->selectRaw('0 AS sold_quantity, 0 AS free_quantity, l.base_quantity AS returned_quantity')
            ->selectRaw('0 AS gross_amount, 0 AS discount_amount, 0 AS net_amount, l.net_amount AS return_net');

        $query = DB::query()->fromSub($invoiceLines->unionAll($returnLines), 'd')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->whereBetween('d.doc_date', [$context->from(), $context->to()]);

        return $context->constrain($query, self::DOCUMENT_FILTERS + [
            'product_id' => 'd.product_id',
            'product_category_id' => 'p.product_category_id',
        ]);
    }
}
