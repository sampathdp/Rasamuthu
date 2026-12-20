<?php

namespace App\Modules\Reporting\Analytics\Receivables;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class CreditUtilizationReport extends ReceivableReport
{
    public function key(): string
    {
        return 'credit-utilization';
    }

    public function title(): string
    {
        return 'Credit limit utilization';
    }

    public function description(): string
    {
        return 'Customers who may buy on credit, or owe without being allowed to, against their limits.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('customer_code', 'Code'),
            Column::text('customer_name', 'Customer'),
            Column::money('credit_limit', 'Credit limit'),
            Column::money('outstanding', 'Outstanding'),
            Column::money('available_credit', 'Available credit'),
            Column::percent('utilization', 'Used %'),
            Column::text('credit_status', 'Credit status'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_code', 'customer_name'];
    }

    public function defaultSort(): ?string
    {
        return '-utilization';
    }

    public function query(ReportContext $context): Builder
    {
        return ReceivableFacts::customers($context)
            ->where(fn (Builder $q) => $q->where('c.is_credit_allowed', true)->orWhere('bal.balance', '>', 0))
            ->selectRaw('c.code AS customer_code, c.name AS customer_name, c.credit_limit, COALESCE(bal.balance, 0) AS outstanding')
            ->selectRaw('GREATEST(c.credit_limit - COALESCE(bal.balance, 0), 0) AS available_credit')
            ->selectRaw('100 * COALESCE(bal.balance, 0) / NULLIF(c.credit_limit, 0) AS utilization')
            ->selectRaw("CASE WHEN NOT c.is_credit_allowed THEN 'Credit not allowed' WHEN COALESCE(bal.balance, 0) > c.credit_limit THEN 'Over limit' WHEN c.credit_limit = 0 THEN 'No limit set' ELSE 'Within limit' END AS credit_status");
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Customers', $rowCount, 'int'),
            $this->card('Credit limits', $totals['credit_limit'] ?? '0.00'),
            $this->card('Outstanding', $totals['outstanding'] ?? '0.00'),
        ];
    }
}
