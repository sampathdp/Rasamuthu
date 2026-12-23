<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per posted return line, with the condition the goods came back in. Only resaleable
 * goods went back into stock; expired and damaged goods only credited the customer.
 */
class ReturnedItemsReport extends QueryReport
{
    public const CONDITION_LABELS = ['sellable' => 'Resaleable', 'expired' => 'Expired', 'damaged' => 'Damaged'];

    public function key(): string
    {
        return 'returned-items';
    }

    public function group(): string
    {
        return 'sales';
    }

    public function title(): string
    {
        return 'Returned items by condition';
    }

    public function description(): string
    {
        return 'Every posted return line with its condition. Resaleable goods went back into stock; expired and damaged goods were not restocked.';
    }

    public function dateBasis(): string
    {
        return 'Return date.';
    }

    public function permissions(): array
    {
        return ['reports.sales.view'];
    }

    public function scope(): ?string
    {
        return 'invoices';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'customer_id', 'product_id', 'product_category_id', 'warehouse_id', 'return_condition'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::date('return_date', 'Date'),
            Column::text('return_number', 'Return'),
            Column::text('invoice_number', 'Original invoice', link: 'invoice:invoice_id'),
            Column::text('customer_name', 'Customer'),
            Column::text('representative', 'Representative'),
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('condition_label', 'Condition'),
            Column::text('stock_effect', 'Stock'),
            Column::qty('quantity', 'Quantity'),
            Column::text('unit', 'Unit'),
            Column::qty('base_quantity', 'Base quantity', total: true),
            Column::money('line_total', 'Credit (incl. tax)'),
            Column::text('warehouse', 'Warehouse'),
            Column::text('reason', 'Reason'),
        ];
    }

    public function searchable(): array
    {
        return ['return_number', 'invoice_number', 'customer_name', 'product_code', 'product_name'];
    }

    public function defaultSort(): ?string
    {
        return '-return_date';
    }

    public function query(ReportContext $context): Builder
    {
        $condition = 'CASE ri.stock_condition';
        foreach (self::CONDITION_LABELS as $value => $label) {
            $condition .= " WHEN '{$value}' THEN '{$label}'";
        }
        $condition .= ' ELSE ri.stock_condition END';

        $query = DB::table('sales_return_items as ri')
            ->join('sales_returns as d', 'd.id', '=', 'ri.sales_return_id')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->join('products as p', 'p.id', '=', 'ri.product_id')
            ->leftJoin('units_of_measure as u', 'u.id', '=', 'ri.unit_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'ri.return_warehouse_id')
            ->leftJoin('sales_invoices as si', 'si.id', '=', 'd.sales_invoice_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->where('d.status', 'posted')
            ->whereBetween('d.return_date', [$context->from(), $context->to()])
            ->selectRaw('d.return_date, d.return_number, si.invoice_number, si.ulid AS invoice_id, c.name AS customer_name, sr.name AS representative')
            ->selectRaw("p.code AS product_code, p.name AS product_name, {$condition} AS condition_label")
            ->selectRaw("CASE WHEN ri.stock_condition = 'sellable' AND p.is_stock_tracked = 1 THEN 'Restocked' ELSE 'Not restocked' END AS stock_effect")
            ->selectRaw('ri.quantity, u.code AS unit, ri.base_quantity, ri.line_total, w.name AS warehouse, d.reason');

        if ($context->warehouseIds !== null) {
            $query->whereIn('ri.return_warehouse_id', $context->warehouseIds ?: [0]);
        }

        return $context->constrain($query, [
            'branch_id' => 'd.branch_id',
            'sales_representative_id' => 'd.sales_representative_id',
            'customer_id' => 'd.customer_id',
            'product_id' => 'ri.product_id',
            'product_category_id' => 'p.product_category_id',
            'warehouse_id' => 'ri.return_warehouse_id',
            'return_condition' => 'ri.stock_condition',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $byCondition = DB::query()->fromSub($this->query($context), 'r')
            ->groupBy('r.condition_label')
            ->selectRaw('r.condition_label, COUNT(*) AS line_count, SUM(r.line_total) AS total')
            ->get()
            ->keyBy('condition_label');

        return array_map(fn (string $label): array => $this->card(
            $label,
            number_format((float) ($byCondition->get($label)->total ?? 0), 2, '.', ''),
            note: (int) ($byCondition->get($label)->line_count ?? 0).' lines',
        ), array_values(self::CONDITION_LABELS));
    }
}
