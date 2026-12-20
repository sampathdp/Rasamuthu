<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class SalesByCategoryReport extends SalesByProductReport
{
    public function key(): string
    {
        return 'sales-by-category';
    }

    public function title(): string
    {
        return 'Category-wise sales';
    }

    public function description(): string
    {
        return 'Posted invoice lines less posted return lines, grouped by product category.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('category', 'Category'),
            Column::int('product_count', 'Products', total: false),
            Column::money('gross_sales', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('returns_net', 'Returns (excl. tax)'),
            Column::money('net_sales', 'Net sales (excl. tax)'),
        ];
    }

    public function searchable(): array
    {
        return ['category'];
    }

    public function query(ReportContext $context): Builder
    {
        return SalesFacts::lines($context)
            ->groupBy('pc.id', 'pc.name')
            ->selectRaw("COALESCE(pc.name, 'No category') AS category, COUNT(DISTINCT d.product_id) AS product_count")
            ->selectRaw('SUM(d.gross_amount) AS gross_sales, SUM(d.discount_amount) AS discounts, SUM(d.return_net) AS returns_net')
            ->selectRaw('SUM(d.net_amount) - SUM(d.return_net) AS net_sales');
    }
}
