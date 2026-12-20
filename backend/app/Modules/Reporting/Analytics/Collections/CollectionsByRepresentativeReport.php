<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class CollectionsByRepresentativeReport extends CollectionReport
{
    public function key(): string
    {
        return 'collections-by-representative';
    }

    public function title(): string
    {
        return 'Representative-wise collections';
    }

    public function description(): string
    {
        return 'Receipts by the representative recorded on the receipt, who need not be the one on the invoice.';
    }

    public function columns(ReportContext $context): array
    {
        return [Column::text('representative', 'Representative'), ...$this->measureColumns()];
    }

    public function searchable(): array
    {
        return ['representative'];
    }

    public function defaultSort(): ?string
    {
        return '-collected';
    }

    public function query(ReportContext $context): Builder
    {
        return CollectionFacts::selectMeasures(CollectionFacts::filtered($context))
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->groupBy('d.sales_representative_id', 'sr.name')
            ->selectRaw("COALESCE(sr.name, 'Not assigned') AS representative");
    }
}
