<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Core\Support\BusinessClock;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Three different events, kept apart: goods returned by a customer (a posted sales return), a
 * posted invoice reversed in the accounts, and a draft cancelled before it reached the accounts.
 */
class ReturnsAndCancellationsReport extends QueryReport
{
    public function key(): string
    {
        return 'sales-returns';
    }

    public function group(): string
    {
        return 'sales';
    }

    public function title(): string
    {
        return 'Sales returns and cancellations';
    }

    public function description(): string
    {
        return 'Goods returned, invoices reversed and draft invoices cancelled. Only returns and reversals touch the accounts.';
    }

    public function dateBasis(): string
    {
        return 'Return date; accounting date of a reversal; day a draft was cancelled.';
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
        return ['period', 'branch_id', 'sales_representative_id', 'customer_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::date('event_date', 'Date'),
            Column::text('event', 'Type'),
            Column::text('reference', 'Reference'),
            Column::text('invoice_number', 'Original invoice', link: 'invoice:invoice_id'),
            Column::text('customer_name', 'Customer'),
            Column::text('representative', 'Representative'),
            Column::money('amount', 'Amount (incl. tax)'),
            Column::text('reason', 'Reason'),
            Column::text('status', 'Status'),
            Column::text('accounting', 'Accounting impact'),
        ];
    }

    public function searchable(): array
    {
        return ['reference', 'invoice_number', 'customer_name'];
    }

    public function defaultSort(): ?string
    {
        return '-event_date';
    }

    public function query(ReportContext $context): Builder
    {
        $returns = DB::table('sales_returns as d')
            ->leftJoin('sales_invoices as si', 'si.id', '=', 'd.sales_invoice_id')
            ->leftJoin('journal_entries as j', fn ($join) => $join->on('j.source_id', '=', 'd.id')
                ->where('j.source_type', 'sales_return')->where('j.source_event', 'posting'))
            ->where('d.status', 'posted')
            ->selectRaw("d.return_date AS event_date, 'Sales return' AS event, d.return_number AS reference")
            ->selectRaw('si.invoice_number, si.ulid AS invoice_id, d.customer_id, d.sales_representative_id, d.branch_id')
            ->selectRaw("d.grand_total AS amount, d.reason, 'Posted' AS status, CONCAT('Journal ', COALESCE(j.entry_number, '-')) AS accounting");

        $reversals = DB::table('sales_invoices as d')
            ->join('journal_entries as j', fn ($join) => $join->on('j.source_id', '=', 'd.id')
                ->where('j.source_type', 'sales_invoice')->where('j.source_event', 'posting'))
            ->join('journal_entries as rev', 'rev.reversal_of_id', '=', 'j.id')
            ->where('d.status', 'reversed')
            ->selectRaw("rev.entry_date AS event_date, 'Invoice reversal' AS event, d.invoice_number AS reference")
            ->selectRaw('d.invoice_number, d.ulid AS invoice_id, d.customer_id, d.sales_representative_id, d.branch_id')
            ->selectRaw("d.grand_total AS amount, d.reversal_reason AS reason, 'Reversed' AS status, CONCAT('Reversal journal ', rev.entry_number) AS accounting");

        // Timestamps are stored in UTC; a cancellation belongs to the business day it was made on.
        $offset = (int) (BusinessClock::today()->getOffset() / 60);
        $cancellations = DB::table('sales_invoices as d')
            ->where('d.status', 'cancelled')
            ->selectRaw("DATE(d.cancelled_at + INTERVAL {$offset} MINUTE) AS event_date, 'Draft cancellation' AS event, d.invoice_number AS reference")
            ->selectRaw('d.invoice_number, d.ulid AS invoice_id, d.customer_id, d.sales_representative_id, d.branch_id')
            ->selectRaw("d.grand_total AS amount, d.cancellation_reason AS reason, 'Cancelled' AS status, 'None' AS accounting");

        $query = DB::query()->fromSub($returns->unionAll($reversals)->unionAll($cancellations), 'e')
            ->join('customers as c', 'c.id', '=', 'e.customer_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'e.sales_representative_id')
            ->whereBetween('e.event_date', [$context->from(), $context->to()])
            ->selectRaw('e.event_date, e.event, e.reference, e.invoice_number, e.invoice_id, c.name AS customer_name, sr.name AS representative')
            ->selectRaw('e.amount, e.reason, e.status, e.accounting');

        return $context->constrain($query, [
            'branch_id' => 'e.branch_id',
            'sales_representative_id' => 'e.sales_representative_id',
            'customer_id' => 'e.customer_id',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $byEvent = DB::query()->fromSub($this->query($context), 'r')
            ->groupBy('r.event')
            ->selectRaw('r.event, COUNT(*) AS documents, SUM(r.amount) AS total')
            ->get()
            ->keyBy('event');

        return array_map(fn (array $card): array => $this->card(
            $card[1],
            (string) number_format((float) ($byEvent->get($card[0])->total ?? 0), 2, '.', ''),
            note: (int) ($byEvent->get($card[0])->documents ?? 0).' documents',
        ), [['Sales return', 'Returns'], ['Invoice reversal', 'Reversed invoices'], ['Draft cancellation', 'Cancelled drafts']]);
    }
}
