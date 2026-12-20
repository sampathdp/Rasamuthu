<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReceiptReversalsReport extends CollectionReport
{
    public function key(): string
    {
        return 'receipt-reversals';
    }

    public function title(): string
    {
        return 'Receipt reversals';
    }

    public function description(): string
    {
        return 'Reversed receipts and the journals that reversed them. Returned cheques are in cheque monitoring.';
    }

    public function dateBasis(): string
    {
        return 'Accounting date of the reversal.';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'customer_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('receipt_number', 'Receipt', link: 'receipt:receipt_id'),
            Column::date('receipt_date', 'Receipt date'),
            Column::text('customer_name', 'Customer'),
            Column::money('amount', 'Original amount'),
            Column::money('reversal_amount', 'Reversed amount'),
            Column::date('reversal_date', 'Reversal date'),
            Column::text('reason', 'Reason'),
            Column::text('reversed_by', 'Reversed by'),
            Column::text('journal', 'Reversal journal'),
        ];
    }

    public function searchable(): array
    {
        return ['receipt_number', 'customer_name', 'journal'];
    }

    public function defaultSort(): ?string
    {
        return '-reversal_date';
    }

    public function query(ReportContext $context): Builder
    {
        $query = DB::table('customer_receipts as d')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->join('journal_entries as j', fn ($join) => $join->on('j.source_id', '=', 'd.id')
                ->where('j.source_type', 'customer_receipt')->where('j.source_event', 'posting'))
            ->join('journal_entries as rev', 'rev.reversal_of_id', '=', 'j.id')
            ->leftJoin('users as u', 'u.id', '=', 'd.reversed_by')
            ->where('d.status', 'reversed')
            ->whereBetween('rev.entry_date', [$context->from(), $context->to()])
            ->selectRaw('d.ulid AS receipt_id, d.receipt_number, d.receipt_date, c.name AS customer_name')
            ->selectRaw('d.total_amount AS amount, rev.total_debit AS reversal_amount, rev.entry_date AS reversal_date')
            ->selectRaw('d.reversal_reason AS reason, u.name AS reversed_by, rev.entry_number AS journal');

        return $context->constrain($query, [
            'branch_id' => 'd.branch_id',
            'sales_representative_id' => 'd.sales_representative_id',
            'customer_id' => 'd.customer_id',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Reversed receipts', $rowCount, 'int'),
            $this->card('Reversed amount', $totals['reversal_amount'] ?? '0.00'),
        ];
    }
}
