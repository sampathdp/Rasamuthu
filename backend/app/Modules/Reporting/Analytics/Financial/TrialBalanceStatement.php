<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Accounting\Reports\TrialBalanceReport;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Support\Collection;

class TrialBalanceStatement extends StatementReport
{
    public function __construct(private readonly TrialBalanceReport $report) {}

    public function key(): string
    {
        return 'trial-balance';
    }

    public function title(): string
    {
        return 'Trial balance';
    }

    public function description(): string
    {
        return 'Opening balance, movement and closing balance of every account.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('account_code', 'Code'),
            Column::text('account_name', 'Account'),
            Column::money('opening_debit', 'Opening debit'),
            Column::money('opening_credit', 'Opening credit'),
            Column::money('period_debit', 'Debit'),
            Column::money('period_credit', 'Credit'),
            Column::money('closing_debit', 'Closing debit'),
            Column::money('closing_credit', 'Closing credit'),
        ];
    }

    public function searchable(): array
    {
        return ['account_code', 'account_name'];
    }

    public function rows(ReportContext $context): Collection
    {
        return collect($this->report->generate($context->to(), $context->from(), $context->branchId)['rows']);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $result = $this->report->generate($context->to(), $context->from(), $context->branchId);

        return [
            $this->card('Closing debits', $result['totals']['closing_debit']),
            $this->card('Closing credits', $result['totals']['closing_credit']),
            $this->card('Balanced', $result['is_balanced'] ? 'Yes' : 'No', 'text'),
        ];
    }
}
