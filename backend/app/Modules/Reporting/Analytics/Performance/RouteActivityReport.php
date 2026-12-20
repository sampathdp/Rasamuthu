<?php

namespace App\Modules\Reporting\Analytics\Performance;

use App\Modules\Core\Support\BusinessClock;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** When each representative's phone reported its position. It says nothing about visits. */
class RouteActivityReport extends QueryReport
{
    public function key(): string
    {
        return 'route-activity';
    }

    public function group(): string
    {
        return 'performance';
    }

    public function title(): string
    {
        return 'Route activity (GPS)';
    }

    public function description(): string
    {
        return 'GPS points received from each representative each day. A GPS point is not a customer visit.';
    }

    public function dateBasis(): string
    {
        return 'Day the point was recorded.';
    }

    public function permissions(): array
    {
        return ['gps.view'];
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::date('activity_date', 'Date'),
            Column::text('representative', 'Representative'),
            Column::int('points', 'GPS points'),
            Column::text('first_point', 'First point'),
            Column::text('last_point', 'Last point'),
        ];
    }

    public function searchable(): array
    {
        return ['representative'];
    }

    public function defaultSort(): ?string
    {
        return '-activity_date';
    }

    public function query(ReportContext $context): Builder
    {
        // Points are stored in UTC and belong to the business day they were recorded on.
        $offset = (int) (BusinessClock::today()->getOffset() / 60);
        $local = "(g.recorded_at + INTERVAL {$offset} MINUTE)";
        $start = BusinessClock::today()->setDateFrom($context->from())->utc();
        $end = BusinessClock::today()->setDateFrom($context->to())->addDay()->utc();

        $query = DB::table('gps_locations as g')
            ->join('sales_representatives as sr', 'sr.id', '=', 'g.sales_representative_id')
            ->where('g.recorded_at', '>=', $start->toDateTimeString())
            ->where('g.recorded_at', '<', $end->toDateTimeString())
            ->groupByRaw("DATE({$local}), sr.id, sr.name")
            ->selectRaw("DATE({$local}) AS activity_date, sr.name AS representative, COUNT(*) AS points")
            ->selectRaw("TIME_FORMAT(MIN({$local}), '%H:%i') AS first_point, TIME_FORMAT(MAX({$local}), '%H:%i') AS last_point");

        return $context->constrain($query, [
            'branch_id' => 'sr.branch_id',
            'sales_representative_id' => 'sr.id',
        ]);
    }
}
