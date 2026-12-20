<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Core\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * A report whose rows come from an existing report service, such as the financial statements.
 * Only for results that stay small (one line per account or representative).
 */
abstract class RowsReport extends Report
{
    /** @return Collection<int, array<string, mixed>> */
    abstract public function rows(ReportContext $context): Collection;

    public function page(ReportContext $context, int $page, int $perPage, ?string $sort, ?string $search): array
    {
        $columns = $this->columns($context);
        $rows = $this->filtered($context, $sort, $search);

        $totals = [];
        foreach ($columns as $column) {
            if ($column->total) {
                $totals[$column->key] = Value::format($column->type, (string) Decimal::sum($rows->map(fn (array $row): string => (string) ($row[$column->key] ?? '0'))));
            }
        }

        return [
            'rows' => array_values($rows->forPage($page, $perPage)->map(fn (array $row): array => $this->format($row, $columns))->all()),
            'total' => $rows->count(),
            'totals' => $totals,
        ];
    }

    public function each(ReportContext $context, ?string $sort, ?string $search): iterable
    {
        $columns = $this->columns($context);

        foreach ($this->filtered($context, $sort, $search) as $row) {
            yield $this->format($row, $columns);
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function filtered(ReportContext $context, ?string $sort, ?string $search): Collection
    {
        $rows = $this->rows($context);

        if ($search !== null && $search !== '' && $this->searchable() !== []) {
            $rows = $rows->filter(fn (array $row): bool => collect($this->searchable())
                ->contains(fn (string $key): bool => str_contains(mb_strtolower((string) ($row[$key] ?? '')), mb_strtolower($search))));
        }

        $sort ??= $this->defaultSort();
        if ($sort !== null) {
            $rows = $rows->sortBy(ltrim($sort, '-'), SORT_NATURAL, str_starts_with($sort, '-'));
        }

        return $rows->values();
    }
}
