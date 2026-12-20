<?php

namespace App\Modules\Reporting\Engine;

/**
 * One report of the Reports & Analytics module. A report declares what it shows and who may see
 * it; filtering, sorting, pagination, totals and export are done the same way for all of them.
 */
abstract class Report
{
    abstract public function key(): string;

    /** sales, collections, receivables, inventory, financial or performance. */
    abstract public function group(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** Which date the figures are taken by. */
    abstract public function dateBasis(): string;

    /**
     * Every one of these is required.
     *
     * @return list<string>
     */
    abstract public function permissions(): array;

    /** @return list<string> names understood by ReportContextFactory */
    abstract public function filters(): array;

    /** Whose rows a user without "view all" is limited to: invoices, receipts, customers or expenses. */
    public function scope(): ?string
    {
        return null;
    }

    /** @return array<string, string> group_by value => label, the first one is the default */
    public function groupings(): array
    {
        return [];
    }

    /** @return list<Column> */
    abstract public function columns(ReportContext $context): array;

    /** @return list<string> column keys the search box matches */
    public function searchable(): array
    {
        return [];
    }

    /** A column key, with a leading "-" for descending. Null keeps the order of the report. */
    public function defaultSort(): ?string
    {
        return null;
    }

    /**
     * KPI cards, from the totals of the whole filtered result (not of one page).
     *
     * @param  array<string, string|int>  $totals
     * @return list<array{label: string, value: string|int|null, type: string, note?: string}>
     */
    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, totals: array<string, string|int>}
     */
    abstract public function page(ReportContext $context, int $page, int $perPage, ?string $sort, ?string $search): array;

    /**
     * Every row of the filtered result, for export.
     *
     * @return iterable<array<string, mixed>>
     */
    abstract public function each(ReportContext $context, ?string $sort, ?string $search): iterable;

    /**
     * @return array{label: string, value: string|int|null, type: string, note?: string}
     */
    protected function card(string $label, string|int|null $value, string $type = 'money', ?string $note = null): array
    {
        return ['label' => $label, 'value' => $value, 'type' => $type] + ($note === null ? [] : ['note' => $note]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<Column>  $columns
     * @return array<string, mixed>
     */
    protected function format(array $row, array $columns): array
    {
        foreach ($columns as $column) {
            $value = $row[$column->key] ?? null;
            $row[$column->key] = $value === null ? null : Value::format($column->type, $value);
        }

        return $row;
    }
}
