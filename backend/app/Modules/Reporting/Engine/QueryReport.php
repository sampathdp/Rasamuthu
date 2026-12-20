<?php

namespace App\Modules\Reporting\Engine;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A report over one database query. The query is wrapped as a subquery, so sorting, searching,
 * counting, totals and pagination all happen in the database and agree with each other.
 */
abstract class QueryReport extends Report
{
    abstract public function query(ReportContext $context): Builder;

    /** SQL that totals a column. Override to leave some rows out of the totals. */
    protected function totalExpression(Column $column): string
    {
        return "SUM(r.`{$column->key}`)";
    }

    public function page(ReportContext $context, int $page, int $perPage, ?string $sort, ?string $search): array
    {
        $columns = $this->columns($context);
        $result = $this->wrapped($context, $search);
        $totals = $this->aggregate($result->clone(), $columns);
        $rows = $this->ordered($result, $columns, $sort)->forPage($page, $perPage)->get()
            ->map(fn (object $row): array => $this->format((array) $row, $columns))
            ->all();

        return ['rows' => array_values($rows), 'total' => $totals['rows'], 'totals' => $totals['totals']];
    }

    public function each(ReportContext $context, ?string $sort, ?string $search): iterable
    {
        $columns = $this->columns($context);

        foreach ($this->ordered($this->wrapped($context, $search), $columns, $sort)->cursor() as $row) {
            yield $this->format((array) $row, $columns);
        }
    }

    /**
     * Totals of the whole filtered result without reading its rows.
     *
     * @return array<string, string|int>
     */
    public function totals(ReportContext $context, ?string $search = null): array
    {
        return $this->aggregate($this->wrapped($context, $search), $this->columns($context))['totals'];
    }

    private function wrapped(ReportContext $context, ?string $search): Builder
    {
        $query = DB::query()->fromSub($this->query($context), 'r');

        if ($search !== null && $search !== '' && $this->searchable() !== []) {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(function (Builder $inner) use ($like): void {
                foreach ($this->searchable() as $column) {
                    $inner->orWhere("r.{$column}", 'like', $like);
                }
            });
        }

        return $query;
    }

    /**
     * @param  list<Column>  $columns
     * @return array{rows: int, totals: array<string, string|int>}
     */
    private function aggregate(Builder $query, array $columns): array
    {
        $totalled = array_values(array_filter($columns, fn (Column $column): bool => $column->total));
        $query->selectRaw('COUNT(*) AS `__rows`');
        foreach ($totalled as $column) {
            $query->selectRaw("{$this->totalExpression($column)} AS `{$column->key}`");
        }
        $row = (array) $query->first();

        $totals = [];
        foreach ($totalled as $column) {
            $totals[$column->key] = Value::format($column->type, $row[$column->key] ?? '0');
        }

        return ['rows' => (int) $row['__rows'], 'totals' => $totals];
    }

    /**
     * @param  list<Column>  $columns
     */
    private function ordered(Builder $query, array $columns, ?string $sort): Builder
    {
        $sort ??= $this->defaultSort();
        if ($sort !== null) {
            $query->orderBy('r.'.ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc');
        }

        // Ties are broken by the leading columns, so pages do not overlap.
        foreach (array_slice($columns, 0, 3) as $column) {
            $query->orderBy("r.{$column->key}");
        }

        return $query;
    }
}
