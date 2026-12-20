<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class SalesByProductReport extends SalesReport
{
    public function key(): string
    {
        return 'sales-by-product';
    }

    public function title(): string
    {
        return 'Product-wise sales';
    }

    public function description(): string
    {
        return 'Posted invoice lines less posted return lines. Quantities are in the base unit and include free issues.';
    }

    public function filters(): array
    {
        return [...parent::filters(), 'product_id', 'product_category_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('category', 'Category'),
            Column::text('unit', 'Unit'),
            Column::qty('sold_quantity', 'Sold'),
            Column::qty('free_quantity', 'Of which free'),
            Column::qty('returned_quantity', 'Returned'),
            Column::money('gross_sales', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('returns_net', 'Returns (excl. tax)'),
            Column::money('net_sales', 'Net sales (excl. tax)'),
        ];
    }

    public function searchable(): array
    {
        return ['product_code', 'product_name'];
    }

    public function defaultSort(): ?string
    {
        return '-net_sales';
    }

    public function query(ReportContext $context): Builder
    {
        return SalesFacts::lines($context)
            ->join('units_of_measure as u', 'u.id', '=', 'p.base_unit_id')
            ->groupBy('p.id', 'p.code', 'p.name', 'pc.name', 'u.code')
            ->selectRaw('p.code AS product_code, p.name AS product_name, pc.name AS category, u.code AS unit')
            ->selectRaw('SUM(d.sold_quantity) AS sold_quantity, SUM(d.free_quantity) AS free_quantity, SUM(d.returned_quantity) AS returned_quantity')
            ->selectRaw('SUM(d.gross_amount) AS gross_sales, SUM(d.discount_amount) AS discounts, SUM(d.return_net) AS returns_net')
            ->selectRaw('SUM(d.net_amount) - SUM(d.return_net) AS net_sales');
    }
}
