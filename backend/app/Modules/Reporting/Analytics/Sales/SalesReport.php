<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;

/** What the sales reports share: who may see them and the sales KPI cards. */
abstract class SalesReport extends QueryReport
{
    public const DATE_BASIS = 'Invoices by invoice date, returns by return date.';

    public function group(): string
    {
        return 'sales';
    }

    public function dateBasis(): string
    {
        return self::DATE_BASIS;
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
        return ['period', 'branch_id', 'sales_representative_id', 'sales_route_id', 'customer_id', 'customer_category_id', 'sale_type'];
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $sales = SalesFacts::totals($context);

        return [
            $this->card('Gross sales', $sales['gross_sales'], note: 'At selling price, before discounts'),
            $this->card('Discounts', $sales['discounts']),
            $this->card('Returns', $sales['returns_total'], note: 'Including tax'),
            $this->card('Net sales', $sales['net_sales'], note: 'Excluding tax, after returns'),
            $this->card('Tax', $sales['tax'], note: 'After returns'),
            $this->card('Invoices', $sales['invoice_count'], 'int'),
            $this->card('Cash sales', $sales['cash_sales'], note: 'Including tax, after returns'),
            $this->card('Credit sales', $sales['credit_sales'], note: 'Including tax, after returns'),
            $this->card('Average invoice', $sales['average_invoice'], note: 'Including tax, before returns'),
        ];
    }
}
