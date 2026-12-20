<?php

namespace App\Modules\Reporting\Analytics\Receivables;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class CustomerOutstandingReport extends ReceivableReport
{
    public function key(): string
    {
        return 'customer-outstanding';
    }

    public function title(): string
    {
        return 'Customer outstanding';
    }

    public function description(): string
    {
        return 'Ledger balance of every customer who owes money or is in credit.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('customer_code', 'Code'),
            Column::text('customer_name', 'Customer'),
            Column::text('representative', 'Representative'),
            Column::text('route', 'Route'),
            Column::money('credit_limit', 'Credit limit'),
            Column::money('outstanding', 'Outstanding'),
            Column::money('available_credit', 'Available credit'),
            Column::money('overdue', 'Overdue'),
            Column::money('opening_balance', 'Of which opening balance'),
            Column::money('unallocated', 'Unallocated receipts'),
            Column::date('last_payment_date', 'Last payment'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_code', 'customer_name'];
    }

    public function defaultSort(): ?string
    {
        return '-outstanding';
    }

    public function query(ReportContext $context): Builder
    {
        return ReceivableFacts::customers($context)
            ->where(fn (Builder $q) => $q->where('bal.balance', '<>', 0)->orWhere('o.open_invoices', '>', 0))
            ->selectRaw('c.code AS customer_code, c.name AS customer_name, sr.name AS representative, rt.name AS route, c.credit_limit')
            ->selectRaw('COALESCE(bal.balance, 0) AS outstanding')
            // As the credit check computes it.
            ->selectRaw('GREATEST(c.credit_limit - COALESCE(bal.balance, 0), 0) AS available_credit')
            ->selectRaw('COALESCE(o.overdue, 0) AS overdue, COALESCE(bal.opening_balance, 0) AS opening_balance')
            ->selectRaw('COALESCE(pay.unallocated, 0) AS unallocated, pay.last_payment_date');
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Customers', $rowCount, 'int'),
            $this->card('Outstanding', $totals['outstanding'] ?? '0.00', note: 'Customer ledger balance'),
            $this->card('Overdue', $totals['overdue'] ?? '0.00', note: 'Open invoices past their due date'),
            $this->card('Unallocated receipts', $totals['unallocated'] ?? '0.00', note: 'Already deducted from outstanding'),
        ];
    }
}
