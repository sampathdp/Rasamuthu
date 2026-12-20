<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class InvoiceRegisterReport extends QueryReport
{
    public function key(): string
    {
        return 'invoice-register';
    }

    public function group(): string
    {
        return 'sales';
    }

    public function title(): string
    {
        return 'Invoice register';
    }

    public function description(): string
    {
        return 'Every invoice of the period. Totals count posted invoices only.';
    }

    public function dateBasis(): string
    {
        return 'Invoice date.';
    }

    public function permissions(): array
    {
        return ['reports.sales.view', 'sales.invoices.view'];
    }

    public function scope(): ?string
    {
        return 'invoices';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'sales_route_id', 'customer_id', 'customer_category_id', 'warehouse_id', 'sale_type', 'invoice_status', 'payment_status'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('invoice_number', 'Invoice', link: 'invoice:invoice_id'),
            Column::date('invoice_date', 'Date'),
            Column::text('customer_code', 'Code'),
            Column::text('customer_name', 'Customer'),
            Column::text('representative', 'Representative'),
            Column::text('route', 'Route'),
            Column::text('branch', 'Branch'),
            Column::money('gross_amount', 'Gross'),
            Column::money('discount', 'Discount'),
            Column::money('tax', 'Tax'),
            Column::money('invoice_total', 'Invoice total'),
            Column::money('paid_amount', 'Paid'),
            Column::money('credited_amount', 'Credited'),
            Column::money('outstanding', 'Outstanding'),
            Column::text('status', 'Status'),
            Column::text('payment_status', 'Payment'),
        ];
    }

    public function searchable(): array
    {
        return ['invoice_number', 'customer_code', 'customer_name'];
    }

    public function defaultSort(): ?string
    {
        return '-invoice_date';
    }

    protected function totalExpression(Column $column): string
    {
        return "SUM(CASE WHEN r.status = 'posted' THEN r.`{$column->key}` ELSE 0 END)";
    }

    public function query(ReportContext $context): Builder
    {
        $query = DB::table('sales_invoices as i')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->join('branches as b', 'b.id', '=', 'i.branch_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'i.sales_representative_id')
            ->leftJoin('sales_routes as rt', 'rt.id', '=', 'i.sales_route_id')
            ->whereBetween('i.invoice_date', [$context->from(), $context->to()])
            ->selectRaw('i.ulid AS invoice_id, i.invoice_number, i.invoice_date, c.code AS customer_code, c.name AS customer_name')
            ->selectRaw('sr.name AS representative, rt.name AS route, b.name AS branch')
            ->selectRaw('i.gross_total AS gross_amount, i.line_discount_total + i.invoice_discount_amount AS discount, i.tax_total AS tax')
            ->selectRaw('i.grand_total AS invoice_total, i.amount_paid AS paid_amount, i.amount_credited AS credited_amount, i.balance_due AS outstanding')
            ->selectRaw('i.status, i.payment_status');

        return $context->constrain($query, [
            'branch_id' => 'i.branch_id',
            'sales_representative_id' => 'i.sales_representative_id',
            'sales_route_id' => 'i.sales_route_id',
            'customer_id' => 'i.customer_id',
            'customer_category_id' => 'c.customer_category_id',
            'warehouse_id' => 'i.warehouse_id',
            'sale_type' => 'i.sale_type',
            'invoice_status' => 'i.status',
            'payment_status' => 'i.payment_status',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Invoices listed', $rowCount, 'int'),
            $this->card('Posted invoice total', $totals['invoice_total'] ?? '0.00'),
            $this->card('Paid', $totals['paid_amount'] ?? '0.00'),
            $this->card('Outstanding', $totals['outstanding'] ?? '0.00'),
        ];
    }
}
