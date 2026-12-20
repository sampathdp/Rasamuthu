<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SalesByRouteReport extends SalesReport
{
    public function key(): string
    {
        return 'sales-by-route';
    }

    public function title(): string
    {
        return 'Route-wise sales';
    }

    public function description(): string
    {
        return 'Sales by the route recorded on each invoice. Customer counts and representatives are the current assignments.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('route', 'Route'),
            Column::text('representatives', 'Assigned representative'),
            Column::int('assigned_customers', 'Customers', total: false),
            Column::int('active_customers', 'Active customers', total: false),
            Column::int('customer_count', 'Customers billed', total: false),
            Column::int('invoice_count', 'Invoices'),
            Column::money('net_sales', 'Net sales (excl. tax)'),
            Column::money('total_incl_tax', 'Total (incl. tax)'),
            Column::money('average_invoice', 'Average invoice', total: false),
        ];
    }

    public function searchable(): array
    {
        return ['route', 'representatives'];
    }

    public function defaultSort(): ?string
    {
        return '-net_sales';
    }

    public function query(ReportContext $context): Builder
    {
        $sales = SalesFacts::selectMeasures(SalesFacts::filtered($context))
            ->groupBy('d.sales_route_id')
            ->selectRaw('d.sales_route_id');

        $customers = DB::table('customers')
            ->whereNull('deleted_at')
            ->whereNotNull('sales_route_id')
            ->when($context->representativeId !== null, fn (Builder $q) => $q->where('default_sales_representative_id', $context->representativeId))
            ->groupBy('sales_route_id')
            ->selectRaw("sales_route_id, COUNT(*) AS assigned_customers, SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_customers");

        $planned = DB::table('sales_route_schedules as s')
            ->join('sales_representatives as sr', 'sr.id', '=', 's.sales_representative_id')
            ->where(fn (Builder $q) => $q->whereNull('s.effective_to')->orWhere('s.effective_to', '>=', $context->today))
            ->groupBy('s.sales_route_id')
            ->selectRaw("s.sales_route_id, GROUP_CONCAT(DISTINCT sr.name ORDER BY sr.name SEPARATOR ', ') AS representatives");

        return DB::query()->fromSub($sales, 's')
            ->leftJoin('sales_routes as rt', 'rt.id', '=', 's.sales_route_id')
            ->leftJoinSub($customers, 'cu', 'cu.sales_route_id', '=', 's.sales_route_id')
            ->leftJoinSub($planned, 'pl', 'pl.sales_route_id', '=', 's.sales_route_id')
            ->selectRaw("COALESCE(rt.name, 'No route') AS route, pl.representatives, COALESCE(cu.assigned_customers, 0) AS assigned_customers, COALESCE(cu.active_customers, 0) AS active_customers")
            ->selectRaw('s.customer_count, s.invoice_count, s.net_sales, s.total_incl_tax, COALESCE(s.average_invoice, 0) AS average_invoice');
    }
}
