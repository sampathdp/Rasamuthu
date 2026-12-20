<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class SalesByCustomerReport extends SalesReport
{
    public function key(): string
    {
        return 'sales-by-customer';
    }

    public function title(): string
    {
        return 'Customer-wise sales';
    }

    public function description(): string
    {
        return 'Posted sales less returns of each customer, with the representative and route the customer is assigned to now.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('customer_code', 'Code'),
            Column::text('customer_name', 'Customer'),
            Column::text('representative', 'Representative'),
            Column::text('route', 'Route'),
            Column::int('invoice_count', 'Invoices'),
            Column::money('gross_sales', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('returns_total', 'Returns (incl. tax)'),
            Column::money('net_sales', 'Net sales (excl. tax)'),
            Column::money('total_incl_tax', 'Total (incl. tax)'),
            Column::date('last_sale_date', 'Last purchase in period'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_code', 'customer_name'];
    }

    public function defaultSort(): ?string
    {
        return '-net_sales';
    }

    public function query(ReportContext $context): Builder
    {
        return SalesFacts::selectMeasures(SalesFacts::filtered($context))
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'c.default_sales_representative_id')
            ->leftJoin('sales_routes as rt', 'rt.id', '=', 'c.sales_route_id')
            ->groupBy('c.id', 'c.code', 'c.name', 'sr.name', 'rt.name')
            ->selectRaw('c.code AS customer_code, c.name AS customer_name, sr.name AS representative, rt.name AS route');
    }
}
