<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Cheques received from customers, with the statuses the cheque register uses. */
class ChequeMonitoringReport extends QueryReport
{
    public function key(): string
    {
        return 'cheques';
    }

    public function group(): string
    {
        return 'collections';
    }

    public function title(): string
    {
        return 'Cheque monitoring';
    }

    public function description(): string
    {
        return 'Cheques received from customers: in hand, deposited, cleared or returned.';
    }

    public function dateBasis(): string
    {
        return 'Day the cheque was received.';
    }

    public function permissions(): array
    {
        return ['collections.receipts.view', 'accounting.cheques.view'];
    }

    public function scope(): ?string
    {
        return 'receipts';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'customer_id', 'cheque_status'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('cheque_number', 'Cheque'),
            Column::date('received_on', 'Received'),
            Column::date('cheque_date', 'Cheque date'),
            Column::text('customer_name', 'Customer'),
            Column::text('bank', 'Bank'),
            Column::money('amount', 'Amount'),
            Column::text('receipt_number', 'Receipt', link: 'receipt:receipt_id'),
            Column::text('status', 'Status'),
            Column::date('deposited_on', 'Deposited'),
            Column::date('cleared_on', 'Cleared'),
            Column::date('returned_on', 'Returned'),
            Column::text('return_reason', 'Return reason'),
        ];
    }

    public function searchable(): array
    {
        return ['cheque_number', 'customer_name', 'receipt_number'];
    }

    public function defaultSort(): ?string
    {
        return 'cheque_date';
    }

    public function query(ReportContext $context): Builder
    {
        $query = DB::table('cheques as q')
            ->join('customers as c', 'c.id', '=', 'q.customer_id')
            ->leftJoin('banks as bk', 'bk.id', '=', 'q.bank_id')
            ->leftJoin('customer_receipt_payments as p', 'p.cheque_id', '=', 'q.id')
            ->leftJoin('customer_receipts as r', 'r.id', '=', 'p.customer_receipt_id')
            ->leftJoin('cash_bank_accounts as a', 'a.id', '=', 'q.custody_account_id')
            ->where('q.direction', 'received')
            ->whereBetween(DB::raw('COALESCE(q.received_on, q.cheque_date)'), [$context->from(), $context->to()])
            ->selectRaw('q.cheque_number, COALESCE(q.received_on, q.cheque_date) AS received_on, q.cheque_date, c.name AS customer_name, bk.name AS bank, q.amount')
            ->selectRaw('r.receipt_number, r.ulid AS receipt_id, q.status, q.deposited_on, q.cleared_on, q.returned_on, q.return_reason');

        // The branch of a cheque is that of its receipt, or of the account holding it.
        if ($context->branchId !== null) {
            $query->where(DB::raw('COALESCE(r.branch_id, a.branch_id)'), $context->branchId);
        }

        return $context->constrain($query, [
            'sales_representative_id' => 'r.sales_representative_id',
            'customer_id' => 'q.customer_id',
            'cheque_status' => 'q.status',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $byStatus = DB::query()->fromSub($this->query($context), 'r')
            ->groupBy('r.status')
            ->selectRaw('r.status, COUNT(*) AS cheques, SUM(r.amount) AS total')
            ->get()
            ->keyBy('status');

        $cards = [];
        foreach (['in_hand' => 'In hand', 'deposited' => 'Deposited, not cleared', 'cleared' => 'Cleared', 'returned' => 'Returned'] as $status => $label) {
            $row = $byStatus->get($status);
            $cards[] = $this->card($label, number_format((float) ($row->total ?? 0), 2, '.', ''), note: (int) ($row->cheques ?? 0).' cheques');
        }

        return $cards;
    }
}
