<?php

namespace App\Modules\Reporting\Analytics\Receivables;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class InvoiceCollectionStatusReport extends ReceivableReport
{
    public function key(): string
    {
        return 'invoice-collection-status';
    }

    public function title(): string
    {
        return 'Invoice collection status';
    }

    public function description(): string
    {
        return 'What has been collected against each posted invoice and what remains. Collected includes uncleared cheques.';
    }

    public function dateBasis(): string
    {
        return 'Invoice date; balances as at today.';
    }

    public function filters(): array
    {
        return ['period', ...parent::filters(), 'collection_status'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('invoice_number', 'Invoice', link: 'invoice:invoice_id'),
            Column::text('customer_name', 'Customer'),
            Column::date('invoice_date', 'Invoice date'),
            Column::date('due_date', 'Due date'),
            Column::money('invoice_amount', 'Invoice amount'),
            Column::money('collected', 'Collected'),
            Column::money('credited', 'Credited'),
            Column::money('outstanding', 'Outstanding'),
            Column::text('payment_status', 'Payment status'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_name', 'invoice_number'];
    }

    public function defaultSort(): ?string
    {
        return '-invoice_date';
    }

    public function query(ReportContext $context): Builder
    {
        $query = ReceivableFacts::invoices($context)
            ->whereBetween('i.invoice_date', [$context->from(), $context->to()])
            ->selectRaw('i.ulid AS invoice_id, i.invoice_number, c.name AS customer_name, i.invoice_date, i.due_date')
            ->selectRaw('i.grand_total AS invoice_amount, i.amount_paid AS collected, i.amount_credited AS credited, i.balance_due AS outstanding')
            ->selectRaw("CASE WHEN i.balance_due > 0 AND i.due_date < ? THEN 'Overdue' WHEN i.payment_status = 'paid' THEN 'Paid' WHEN i.payment_status = 'partial' THEN 'Part paid' ELSE 'Unpaid' END AS payment_status", [$context->today]);

        $status = $context->get('collection_status');
        if ($status === 'overdue') {
            $query->where('i.balance_due', '>', 0)->where('i.due_date', '<', $context->today);
        } elseif ($status !== null) {
            $query->where('i.payment_status', $status);
        }

        return $query;
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Invoices', $rowCount, 'int'),
            $this->card('Invoiced', $totals['invoice_amount'] ?? '0.00'),
            $this->card('Collected', $totals['collected'] ?? '0.00'),
            $this->card('Outstanding', $totals['outstanding'] ?? '0.00'),
        ];
    }
}
