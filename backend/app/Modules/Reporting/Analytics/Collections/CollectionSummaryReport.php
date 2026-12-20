<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class CollectionSummaryReport extends CollectionReport
{
    /** group_by => [label, SQL group expression, SQL label expression] */
    private const GROUPS = [
        'day' => ['Day', 'd.receipt_date', 'd.receipt_date'],
        'week' => ['Week', "DATE_FORMAT(d.receipt_date, '%x-W%v')", "DATE_FORMAT(d.receipt_date, '%x-W%v')"],
        'month' => ['Month', "DATE_FORMAT(d.receipt_date, '%Y-%m')", "DATE_FORMAT(d.receipt_date, '%Y-%m')"],
        'representative' => ['Representative', 'd.sales_representative_id, sr.name', "COALESCE(sr.name, 'Not assigned')"],
        'branch' => ['Branch', 'd.branch_id, b.name', 'b.name'],
        'method' => ['Payment method', 'd.payment_method_id, m.name', 'm.name'],
        'account' => ['Cash/bank account', 'd.cash_bank_account_id, a.name', 'a.name'],
    ];

    public function key(): string
    {
        return 'collection-summary';
    }

    public function title(): string
    {
        return 'Collection summary';
    }

    public function description(): string
    {
        return 'Customer receipts by state and method. Returned cheques and reversed receipts are not collections.';
    }

    public function groupings(): array
    {
        return array_map(fn (array $group): string => $group[0], self::GROUPS);
    }

    public function columns(ReportContext $context): array
    {
        $group = (string) $context->get('group_by');

        return [
            $group === 'day' ? Column::date('group_label', 'Date') : Column::text('group_label', self::GROUPS[$group][0]),
            ...$this->measureColumns(),
        ];
    }

    public function defaultSort(): ?string
    {
        return 'group_label';
    }

    public function query(ReportContext $context): Builder
    {
        [, $groupBy, $label] = self::GROUPS[(string) $context->get('group_by')];

        return CollectionFacts::selectMeasures(CollectionFacts::filtered($context))
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->leftJoin('branches as b', 'b.id', '=', 'd.branch_id')
            ->join('payment_methods as m', 'm.id', '=', 'd.payment_method_id')
            ->join('cash_bank_accounts as a', 'a.id', '=', 'd.cash_bank_account_id')
            ->groupByRaw($groupBy)
            ->selectRaw("{$label} AS group_label");
    }
}
