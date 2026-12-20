<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class TaxSummaryReport extends QueryReport
{
    public function key(): string
    {
        return 'tax-summary';
    }

    public function group(): string
    {
        return 'financial';
    }

    public function title(): string
    {
        return 'Tax summary';
    }

    public function description(): string
    {
        return 'Tax recorded on posted documents, by tax type and rate. Reversals are netted off.';
    }

    public function dateBasis(): string
    {
        return 'Tax transaction date.';
    }

    public function permissions(): array
    {
        return ['tax.view'];
    }

    public function filters(): array
    {
        return ['period', 'branch_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('tax', 'Tax'),
            Column::text('direction', 'Direction'),
            Column::percent('rate', 'Rate %'),
            Column::money('taxable_amount', 'Taxable amount', total: false),
            Column::money('tax_amount', 'Tax amount', total: false),
        ];
    }

    public function defaultSort(): ?string
    {
        return 'tax';
    }

    public function query(ReportContext $context): Builder
    {
        $query = DB::table('tax_transactions as t')
            ->join('tax_types as ty', 'ty.id', '=', 't.tax_type_id')
            ->leftJoin('tax_rates as tr', 'tr.id', '=', 't.tax_rate_id')
            ->join('journal_entries as j', 'j.id', '=', 't.journal_entry_id')
            ->whereBetween('t.transaction_date', [$context->from(), $context->to()])
            ->groupBy('ty.id', 'ty.name', 't.direction', 'tr.id', 'tr.rate')
            ->selectRaw('ty.name AS tax, t.direction, tr.rate, SUM(t.taxable_amount) AS taxable_amount, SUM(t.tax_amount) AS tax_amount');

        return $context->constrain($query, ['branch_id' => 'j.branch_id']);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $byDirection = DB::query()->fromSub($this->query($context), 'r')
            ->groupBy('r.direction')
            ->selectRaw('r.direction, SUM(r.tax_amount) AS total')
            ->pluck('total', 'direction');
        $output = number_format((float) ($byDirection['output'] ?? 0), 2, '.', '');
        $input = number_format((float) ($byDirection['input'] ?? 0), 2, '.', '');

        return [
            $this->card('Output tax', $output, note: 'Charged on sales'),
            $this->card('Input tax', $input, note: 'Paid on purchases'),
        ];
    }
}
