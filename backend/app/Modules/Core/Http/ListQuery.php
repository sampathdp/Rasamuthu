<?php

namespace App\Modules\Core\Http;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * Shared list-endpoint conventions: free-text search, sorting with an explicit allowlist
 * ("name" ascending, "-name" descending) and bounded page sizes.
 */
final class ListQuery
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /** Query-string boolean filter: accepts 1/0/true/false; read it with $request->boolean(). */
    public const BOOLEAN_FILTER = ['nullable', 'in:0,1,true,false'];

    /**
     * Validation rules for the common list parameters plus endpoint-specific filters.
     *
     * @param  list<string>  $sortable
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function rules(array $sortable, array $filters = []): array
    {
        $sorts = array_merge($sortable, array_map(fn (string $column): string => "-{$column}", $sortable));

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in($sorts)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ] + $filters;
    }

    /**
     * Case-insensitive "contains" search over the given columns. LIKE wildcards in the term
     * are escaped so "%" and "_" match literally.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @param  list<string>  $columns
     * @return TBuilder
     */
    public static function search(Builder $query, ?string $term, array $columns): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        $pattern = '%'.addcslashes($term, '\\%_').'%';

        return $query->where(function (Builder $inner) use ($columns, $pattern): void {
            foreach ($columns as $column) {
                $inner->orWhere($column, 'like', $pattern);
            }
        });
    }

    /**
     * Applies an allowlisted sort (already validated by rules()) with the primary key as a
     * stable tie-breaker so pagination never repeats or skips rows.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function sort(Builder $query, ?string $sort, string $default): Builder
    {
        $sort ??= $default;
        $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc');

        return $query->orderBy('id');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function perPage(array $validated): int
    {
        return (int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE);
    }
}
