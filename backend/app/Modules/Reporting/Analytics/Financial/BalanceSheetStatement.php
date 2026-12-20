<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Accounting\Reports\BalanceSheetReport;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Support\Collection;

class BalanceSheetStatement extends StatementReport
{
    private const SECTIONS = ['assets' => 'Assets', 'liabilities' => 'Liabilities', 'equity' => 'Equity'];

    public function __construct(private readonly BalanceSheetReport $report) {}

    public function key(): string
    {
        return 'balance-sheet';
    }

    public function title(): string
    {
        return 'Balance sheet';
    }

    public function description(): string
    {
        return 'Assets, liabilities and equity on the last day of the period.';
    }

    public function filters(): array
    {
        return ['as_of', 'branch_id'];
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
        $statement = $this->report->generate($context->to(), $context->branchId);
        $rows = collect();
        foreach (self::SECTIONS as $key => $section) {
            foreach ($statement[$key]['accounts'] as $account) {
                $rows->push(['section' => $section] + $account);
            }
        }
        // Profit not yet closed to retained earnings, without which the two sides would differ.
        $rows->push(['section' => 'Equity', 'account_code' => null, 'account_name' => 'Unappropriated earnings', 'amount' => $statement['unappropriated_earnings']]);

        return $rows;
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $statement = $this->report->generate($context->to(), $context->branchId);

        return [
            $this->card('Total assets', $statement['assets']['total']),
            $this->card('Total liabilities', $statement['liabilities']['total']),
            $this->card('Total equity', $statement['total_equity']),
            $this->card('Balanced', $statement['is_balanced'] ? 'Yes' : 'No', 'text'),
        ];
    }
}
