<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The validated filters of one report request, with the branch lock and the row-level scope of
 * the signed-in user already applied. Reports read their restrictions from here only, never from
 * the request.
 */
final class ReportContext
{
    /**
     * @param  array<string, mixed>  $filters  validated values; ids are internal
     * @param  list<int>|null  $warehouseIds  null when every warehouse is visible
     */
    public function __construct(
        public readonly User $user,
        private readonly array $filters,
        public readonly ?int $branchId,
        public readonly ?int $representativeId,
        public readonly ?array $warehouseIds,
        public readonly bool $seesCost,
        public readonly string $today,
    ) {}

    public function get(string $name): mixed
    {
        return match ($name) {
            'branch_id' => $this->branchId,
            'sales_representative_id' => $this->representativeId,
            default => $this->filters[$name] ?? null,
        };
    }

    public function from(): string
    {
        return $this->filters['date_from'] ?? substr($this->to(), 0, 8).'01';
    }

    public function to(): string
    {
        return $this->filters['date_to'] ?? $this->today;
    }

    /**
     * The same user and scope with other filter values, such as another grouping.
     *
     * @param  array<string, mixed>  $filters
     */
    public function with(array $filters): self
    {
        return new self(
            $this->user,
            $filters + $this->filters,
            $this->branchId,
            $this->representativeId,
            $this->warehouseIds,
            $this->seesCost,
            $this->today,
        );
    }

    /** The same user and filters over another period. */
    public function forPeriod(string $from, string $to): self
    {
        return new self(
            $this->user,
            ['date_from' => $from, 'date_to' => $to] + $this->filters,
            $this->branchId,
            $this->representativeId,
            $this->warehouseIds,
            $this->seesCost,
            $this->today,
        );
    }

    /** The period of the same length that ends the day before this one starts. */
    public function previousPeriod(): self
    {
        $from = CarbonImmutable::parse($this->from());
        $days = (int) $from->diffInDays(CarbonImmutable::parse($this->to())) + 1;

        return $this->forPeriod($from->subDays($days)->toDateString(), $from->subDay()->toDateString());
    }

    /**
     * Applies the named filters that are set. A representative id of zero is a real filter that
     * matches nothing, so only null is skipped.
     *
     * @param  array<string, string>  $columns  filter name => column
     */
    public function constrain(Builder $query, array $columns): Builder
    {
        foreach ($columns as $name => $column) {
            $value = $this->get($name);
            if ($value !== null) {
                $query->where($column, $value);
            }
        }

        return $query;
    }
}
