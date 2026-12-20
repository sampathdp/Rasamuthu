<?php

namespace App\Modules\Reporting\Analytics\Performance;

use App\Modules\Reporting\Analytics\Collections\CollectionFacts;
use App\Modules\Reporting\Analytics\Receivables\ReceivableFacts;
use App\Modules\Reporting\Analytics\Sales\SalesFacts;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sales, collections and receivables of each representative side by side, from the same
 * definitions as the sales, collection and receivables reports. Sales follow the representative
 * on the invoice, collections the one on the receipt, and outstanding the one the customer is
 * assigned to now.
 */
class RepresentativePerformanceReport extends QueryReport
{
    public function key(): string
    {
        return 'representative-performance';
    }

    public function group(): string
    {
        return 'performance';
    }

    public function title(): string
    {
        return 'Representative performance';
    }

    public function description(): string
    {
        return 'Sales by the invoice representative, collections by the receipt representative, outstanding by the customer\'s assigned representative.';
    }

    public function dateBasis(): string
    {
        return 'Invoice, return and receipt dates; outstanding as at today.';
    }

    public function permissions(): array
    {
        return ['reports.sales.view', 'sales.invoices.view_all', 'collections.receipts.view_all'];
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('representative', 'Representative'),
            Column::int('invoice_count', 'Invoices'),
            Column::int('customer_count', 'Customers billed', total: false),
            Column::money('net_sales', 'Net sales (excl. tax)'),
            Column::money('total_incl_tax', 'Sales (incl. tax)'),
            Column::money('average_invoice', 'Average invoice', total: false),
            Column::money('collected', 'Posted collections'),
            Column::money('outstanding', 'Outstanding today'),
            Column::money('overdue', 'Overdue today'),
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
        $sales = SalesFacts::selectMeasures(SalesFacts::filtered($context))
            ->groupBy('d.sales_representative_id')
            ->selectRaw('d.sales_representative_id AS representative_id');

        $collections = CollectionFacts::selectMeasures(CollectionFacts::filtered($context))
            ->groupBy('d.sales_representative_id')
            ->selectRaw('d.sales_representative_id AS representative_id');

        $receivables = ReceivableFacts::customers($context)
            ->groupBy('c.default_sales_representative_id')
            ->selectRaw('c.default_sales_representative_id AS representative_id, SUM(COALESCE(bal.balance, 0)) AS outstanding, SUM(COALESCE(o.overdue, 0)) AS overdue');

        $query = DB::table('sales_representatives as sr')
            ->leftJoinSub($sales, 's', 's.representative_id', '=', 'sr.id')
            ->leftJoinSub($collections, 'k', 'k.representative_id', '=', 'sr.id')
            ->leftJoinSub($receivables, 'o', 'o.representative_id', '=', 'sr.id')
            // Representatives with nothing to show are left out.
            ->where(fn (Builder $q) => $q->whereNotNull('s.representative_id')->orWhereNotNull('k.representative_id')->orWhere('o.outstanding', '<>', 0))
            ->selectRaw('sr.name AS representative, COALESCE(s.invoice_count, 0) AS invoice_count, COALESCE(s.customer_count, 0) AS customer_count')
            ->selectRaw('COALESCE(s.net_sales, 0) AS net_sales, COALESCE(s.total_incl_tax, 0) AS total_incl_tax, COALESCE(s.average_invoice, 0) AS average_invoice')
            ->selectRaw('COALESCE(k.collected, 0) AS collected, COALESCE(o.outstanding, 0) AS outstanding, COALESCE(o.overdue, 0) AS overdue');

        return $context->constrain($query, ['sales_representative_id' => 'sr.id']);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Net sales', $totals['net_sales'] ?? '0.00', note: 'Excluding tax'),
            $this->card('Posted collections', $totals['collected'] ?? '0.00'),
            $this->card('Outstanding', $totals['outstanding'] ?? '0.00', note: 'As at today'),
            $this->card('Overdue', $totals['overdue'] ?? '0.00', note: 'As at today'),
        ];
    }
}
