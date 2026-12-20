<?php

namespace App\Modules\Reporting\Analytics\Sales;

use App\Modules\Core\Support\Decimal;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;

/** Sales summary by a chosen grouping, and its fixed daily and monthly forms. */
abstract class SalesByPeriodReport extends SalesReport
{
    /** group_by => [label, SQL group expression, SQL label expression] */
    private const GROUPS = [
        'day' => ['Day', 'd.doc_date', 'd.doc_date'],
        'week' => ['Week', "DATE_FORMAT(d.doc_date, '%x-W%v')", "DATE_FORMAT(d.doc_date, '%x-W%v')"],
        'month' => ['Month', "DATE_FORMAT(d.doc_date, '%Y-%m')", "DATE_FORMAT(d.doc_date, '%Y-%m')"],
        'quarter' => ['Quarter', "CONCAT(YEAR(d.doc_date), '-Q', QUARTER(d.doc_date))", "CONCAT(YEAR(d.doc_date), '-Q', QUARTER(d.doc_date))"],
        'year' => ['Year', 'YEAR(d.doc_date)', 'YEAR(d.doc_date)'],
        'representative' => ['Representative', 'd.sales_representative_id, sr.name', "COALESCE(sr.name, 'Not assigned')"],
        'branch' => ['Branch', 'd.branch_id, b.name', 'b.name'],
        'route' => ['Route', 'd.sales_route_id, rt.name', "COALESCE(rt.name, 'No route')"],
        'customer' => ['Customer', 'd.customer_id, c.name', 'c.name'],
        'origin' => ['Origin', 'd.origin', 'd.origin'],
    ];

    /** The grouping of a report that offers no choice. */
    protected function fixedGroup(): ?string
    {
        return null;
    }

    public function groupings(): array
    {
        return $this->fixedGroup() === null ? array_map(fn (array $group): string => $group[0], self::GROUPS) : [];
    }

    private function groupOf(ReportContext $context): string
    {
        return $this->fixedGroup() ?? (string) $context->get('group_by');
    }

    public function columns(ReportContext $context): array
    {
        $group = $this->groupOf($context);
        $label = self::GROUPS[$group][0];

        $columns = [
            $group === 'day' ? Column::date('group_label', 'Date') : Column::text('group_label', $label),
            Column::int('invoice_count', 'Invoices'),
            Column::money('gross_sales', 'Gross sales'),
            Column::money('discounts', 'Discounts'),
            Column::money('returns_total', 'Returns (incl. tax)'),
            Column::money('net_sales', 'Net sales (excl. tax)'),
            Column::money('tax', 'Tax'),
            Column::money('total_incl_tax', 'Total (incl. tax)'),
            Column::money('cash_sales', 'Cash sales'),
            Column::money('credit_sales', 'Credit sales'),
        ];
        if ($context->seesCost) {
            $columns[] = Column::money('cost', 'Cost');
            $columns[] = Column::money('gross_margin', 'Gross margin');
        }

        return $columns;
    }

    public function defaultSort(): ?string
    {
        return 'group_label';
    }

    public function query(ReportContext $context): Builder
    {
        [, $groupBy, $label] = self::GROUPS[$this->groupOf($context)];

        return SalesFacts::selectMeasures(SalesFacts::filtered($context))
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->leftJoin('sales_routes as rt', 'rt.id', '=', 'd.sales_route_id')
            ->leftJoin('branches as b', 'b.id', '=', 'd.branch_id')
            ->groupByRaw($groupBy)
            ->selectRaw("{$label} AS group_label");
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $current = SalesFacts::totals($context)['net_sales'];
        $previous = $context->previousPeriod();
        $before = SalesFacts::totals($previous)['net_sales'];

        $cards = parent::summary($context, $totals, $rowCount);
        $cards[] = $this->card('Net sales, previous period', (string) $before, note: "{$previous->from()} to {$previous->to()}");
        $cards[] = $this->card('Change', Decimal::of($before)->isZero()
            ? null
            : (string) Decimal::of($current)->minus($before)->multipliedBy(100)->dividedBy(Decimal::of($before)->abs(), 2, RoundingMode::HalfUp), 'percent');

        return $cards;
    }
}
