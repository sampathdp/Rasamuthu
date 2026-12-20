<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReceiptRegisterReport extends CollectionReport
{
    public function key(): string
    {
        return 'receipt-register';
    }

    public function title(): string
    {
        return 'Receipt register';
    }

    public function description(): string
    {
        return 'Every receipt of the period. Totals count posted receipts only; returned cheques are shown apart.';
    }

    public function filters(): array
    {
        return [...parent::filters(), 'receipt_status'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('receipt_number', 'Receipt', link: 'receipt:receipt_id'),
            Column::date('receipt_date', 'Date'),
            Column::text('customer_name', 'Customer'),
            Column::text('representative', 'Representative'),
            Column::text('recorded_by', 'Recorded by'),
            Column::text('methods', 'Method'),
            Column::text('accounts', 'Account'),
            Column::text('reference_numbers', 'Reference'),
            Column::money('amount', 'Amount'),
            Column::money('returned_amount', 'Returned cheques'),
            Column::text('status', 'Status'),
            Column::text('allocation', 'Allocation'),
            Column::money('unallocated', 'Unallocated'),
        ];
    }

    public function searchable(): array
    {
        return ['receipt_number', 'customer_name', 'reference_numbers'];
    }

    public function defaultSort(): ?string
    {
        return '-receipt_date';
    }

    protected function totalExpression(Column $column): string
    {
        return "SUM(CASE WHEN r.status = 'posted' THEN r.`{$column->key}` ELSE 0 END)";
    }

    public function query(ReportContext $context): Builder
    {
        $tenders = DB::table('customer_receipt_payments as p')
            ->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->join('cash_bank_accounts as a', 'a.id', '=', 'p.cash_bank_account_id')
            ->leftJoin('cheques as q', 'q.id', '=', 'p.cheque_id')
            ->groupBy('p.customer_receipt_id')
            ->selectRaw('p.customer_receipt_id')
            ->selectRaw("GROUP_CONCAT(DISTINCT m.name ORDER BY m.name SEPARATOR ', ') AS methods")
            ->selectRaw("GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR ', ') AS accounts")
            ->selectRaw("GROUP_CONCAT(p.reference ORDER BY p.line_number SEPARATOR ', ') AS reference_numbers")
            ->selectRaw("SUM(CASE WHEN q.status = 'returned' THEN p.amount ELSE 0 END) AS returned_amount");

        $query = DB::table('customer_receipts as d')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.created_by')
            ->leftJoinSub($tenders, 't', 't.customer_receipt_id', '=', 'd.id')
            ->whereBetween('d.receipt_date', [$context->from(), $context->to()])
            ->selectRaw('d.ulid AS receipt_id, d.receipt_number, d.receipt_date, c.name AS customer_name, sr.name AS representative, u.name AS recorded_by')
            ->selectRaw('t.methods, t.accounts, t.reference_numbers, d.total_amount AS amount, COALESCE(t.returned_amount, 0) AS returned_amount, d.status')
            ->selectRaw("CASE WHEN d.status <> 'posted' THEN NULL WHEN d.unallocated_amount = 0 THEN 'Allocated' WHEN d.allocated_amount = 0 THEN 'Unallocated' ELSE 'Part allocated' END AS allocation")
            ->selectRaw("CASE WHEN d.status = 'posted' THEN d.unallocated_amount ELSE 0 END AS unallocated");

        // A method or account filter keeps the receipts that have such a payment line.
        foreach (['payment_method_id', 'cash_bank_account_id'] as $filter) {
            if ($context->get($filter) !== null) {
                $query->whereExists(fn (Builder $q) => $q->from('customer_receipt_payments as f')
                    ->whereColumn('f.customer_receipt_id', 'd.id')
                    ->where("f.{$filter}", $context->get($filter)));
            }
        }

        return $context->constrain($query, [
            'branch_id' => 'd.branch_id',
            'sales_representative_id' => 'd.sales_representative_id',
            'sales_route_id' => 'c.sales_route_id',
            'customer_id' => 'd.customer_id',
            'customer_category_id' => 'c.customer_category_id',
            'receipt_status' => 'd.status',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Receipts listed', $rowCount, 'int'),
            $this->card('Posted receipt total', $totals['amount'] ?? '0.00'),
            $this->card('Returned cheques', $totals['returned_amount'] ?? '0.00'),
            $this->card('Unallocated', $totals['unallocated'] ?? '0.00'),
        ];
    }
}
