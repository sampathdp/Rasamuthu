<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class SalesByRepresentativeReport extends SalesReport
{
    public function key(): string
    {
        return 'sales-by-representative';
    }

    public function title(): string
    {
        return 'Representative-wise sales';
    }

    public function description(): string
    {
        return 'Posted sales less returns of each representative named on the invoice.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('representative', 'Representative'),
            Column::int('invoice_count', 'Invoices'),
            Column::int('customer_count', 'Customers', total: false),
            Column::money('gross_sales', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('returns_total', 'Returns (incl. tax)'),
            Column::money('net_sales', 'Net sales (excl. tax)'),
            Column::money('total_incl_tax', 'Total (incl. tax)'),
            Column::money('average_invoice', 'Average invoice', total: false),
        ];
    }

    public function searchable(): array
    {
        return ['representative'];
    }

    public function defaultSort(): ?string
    {
        return '-net_sales';
    }

    public function query(ReportContext $context): Builder
    {
        return SalesFacts::selectMeasures(SalesFacts::filtered($context))
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->groupBy('d.sales_representative_id', 'sr.name')
            ->selectRaw("COALESCE(sr.name, 'Not assigned') AS representative");
    }
}
