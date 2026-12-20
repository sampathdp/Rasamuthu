<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Accounting\Reports\ProfitAndLossReport;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Support\Collection;

class ProfitAndLossStatement extends StatementReport
{
    private const SECTIONS = ['revenue' => 'Revenue', 'cost_of_sales' => 'Cost of sales', 'expenses' => 'Expenses'];

    public function __construct(private readonly ProfitAndLossReport $report) {}

    public function key(): string
    {
        return 'profit-and-loss';
    }

    public function title(): string
    {
        return 'Profit and loss';
    }

    public function description(): string
    {
        return 'Revenue, cost of sales and expenses of the period. Year-end closing entries are left out.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('section', 'Section')->unsortable(),
            Column::text('account_code', 'Code')->unsortable(),
            Column::text('account_name', 'Account')->unsortable(),
            Column::money('amount', 'Amount', total: false)->unsortable(),
        ];
    }

    public function rows(ReportContext $context): Collection
    {
        $statement = $this->report->generate($context->from(), $context->to(), $context->branchId);
        $rows = collect();
        foreach (self::SECTIONS as $key => $section) {
            foreach ($statement[$key]['accounts'] as $account) {
                $rows->push(['section' => $section] + $account);
            }
        }

        return $rows;
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $statement = $this->report->generate($context->from(), $context->to(), $context->branchId);

        return [
            $this->card('Revenue', $statement['revenue']['total']),
            $this->card('Cost of sales', $statement['cost_of_sales']['total']),
            $this->card('Gross profit', $statement['gross_profit']),
            $this->card('Expenses', $statement['expenses']['total']),
            $this->card('Net profit', $statement['net_profit']),
        ];
    }
}
