<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\Report;
use App\Modules\Reporting\Engine\ReportCatalogue;
use App\Modules\Reporting\Engine\ReportContext;
use App\Modules\Reporting\Engine\ReportContextFactory;
use App\Modules\Reporting\Engine\ReportDashboard;
use App\Modules\Reporting\Engine\ReportExporter;
use App\Modules\Reporting\Engine\ReportFilterOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reports & Analytics. One set of endpoints serves every report of the catalogue; each report
 * carries its own permissions, filters and columns. Representatives are limited to their own
 * figures and branch-locked users to their branch, whatever they send.
 *
 * @tags Reports - Analytics
 */
class AnalyticsController extends Controller
{
    /** The most rows one page holds; a printed report is one such page. */
    public const MAX_PAGE = 5000;

    /** The dashboard runs many totals, so it is kept briefly. The reports themselves never are. */
    private const DASHBOARD_SECONDS = 60;

    public function __construct(
        private readonly ReportCatalogue $catalogue,
        private readonly ReportContextFactory $contexts,
    ) {}

    /** The reports the signed-in user may open, and the ones that cannot be built yet. */
    public function catalog(Request $request): JsonResponse
    {
        $reports = array_map(fn (Report $report): array => $this->definition($report), $this->catalogue->permitted($this->user($request)));

        return ApiResponse::success(['reports' => $reports, 'unavailable' => ReportCatalogue::UNAVAILABLE]);
    }

    /** The choices of the filter dropdowns, limited to what the user may see. */
    public function filterOptions(Request $request, ReportFilterOptions $options): JsonResponse
    {
        return ApiResponse::success($options->for($this->user($request)));
    }

    /**
     * KPI cards and chart series for the period. Filters: date_from, date_to, branch_id,
     * sales_representative_id.
     */
    public function dashboard(Request $request, ReportDashboard $dashboard): JsonResponse
    {
        $user = $this->user($request);
        // Read before the build, which turns public ids in the request into internal ones.
        $key = 'reports:dashboard:'.$user->id.':'.md5((string) json_encode([
            $request->only(['date_from', 'date_to', 'branch_id', 'sales_representative_id']),
            array_map(fn (Report $report): string => $report->key(), $this->catalogue->permitted($user)),
            BranchAccess::lockedBranchId(),
            BusinessClock::todayString(),
        ]));

        return ApiResponse::success(Cache::remember($key, self::DASHBOARD_SECONDS, fn (): array => $dashboard->build($request, $user)));
    }

    /**
     * One page of a report with its KPI cards and the totals of the whole filtered result.
     * `sort` is a column key, with a leading "-" for descending.
     */
    public function run(Request $request, string $key): JsonResponse
    {
        $report = $this->report($request, $key);
        $context = $this->contexts->make($report, $request);
        $columns = $report->columns($context);
        $paging = $this->paging($request, $columns);

        $perPage = (int) ($paging['per_page'] ?? 50);
        $page = (int) ($paging['page'] ?? 1);
        $result = $report->page($context, $page, $perPage, $paging['sort'] ?? null, $paging['search'] ?? null);

        return ApiResponse::success([
            'report' => $this->definition($report),
            'columns' => array_map(fn (Column $column): array => $column->toArray(), $columns),
            'rows' => $result['rows'],
            'totals' => (object) $result['totals'],
            'summary' => $report->summary($context, $result['totals'], $result['total']),
            'filters' => $this->contexts->describe($report, $context),
            'generated_at' => now(BusinessClock::timezone())->format('Y-m-d H:i'),
        ], meta: [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $result['total'],
            'last_page' => max(1, (int) ceil($result['total'] / $perPage)),
        ]);
    }

    /** The whole filtered report as a CSV or Excel file, with the same filters as on screen. */
    public function export(Request $request, string $key, ReportExporter $exporter): Response
    {
        $report = $this->report($request, $key);
        $format = $request->validate(['format' => ['required', 'in:csv,xlsx']])['format'];
        $context = $this->contexts->make($report, $request);
        $columns = $report->columns($context);
        $paging = $this->paging($request, $columns);
        $sort = $paging['sort'] ?? null;
        $search = $paging['search'] ?? null;

        $heading = [
            ['label' => 'Report', 'value' => $report->title()],
            ['label' => 'Generated', 'value' => now(BusinessClock::timezone())->format('Y-m-d H:i')],
            ['label' => 'Date basis', 'value' => $report->dateBasis()],
            ...array_map(fn (array $filter): array => ['label' => $filter['label'], 'value' => $filter['value']], $this->contexts->describe($report, $context)),
            ...($search !== null ? [['label' => 'Search', 'value' => $search]] : []),
        ];
        // Totals come from the first page, which already covers the whole filtered result.
        $totals = $report->page($context, 1, 1, null, $search)['totals'];
        $filename = $report->key().'-'.$this->stamp($report, $context);

        return $format === 'csv'
            ? $exporter->csv($filename, $columns, $heading, $report->each($context, $sort, $search), $totals)
            : $exporter->xlsx($filename, $columns, $heading, $report->each($context, $sort, $search), $totals);
    }

    private function stamp(Report $report, ReportContext $context): string
    {
        return in_array('period', $report->filters(), true) ? "{$context->from()}-{$context->to()}" : $context->today;
    }

    /**
     * @param  list<Column>  $columns
     * @return array{page?: int|string, per_page?: int|string, sort?: string, search?: string}
     */
    private function paging(Request $request, array $columns): array
    {
        $sortable = [];
        foreach ($columns as $column) {
            if ($column->sortable) {
                array_push($sortable, $column->key, '-'.$column->key);
            }
        }

        /** @var array{page?: int|string, per_page?: int|string, sort?: string, search?: string} $paging */
        $paging = array_filter($request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
            'sort' => ['nullable', 'string', 'in:'.implode(',', $sortable)],
            'search' => ['nullable', 'string', 'max:60'],
        ]), fn (mixed $value): bool => $value !== null && $value !== '');

        return $paging;
    }

    private function report(Request $request, string $key): Report
    {
        $report = $this->catalogue->find($key)
            ?? throw new BusinessRuleException('NOT_FOUND', 'The requested report was not found.', status: 404);

        abort_unless($this->catalogue->allows($report, $this->user($request)), 403);

        return $report;
    }

    /** @return array<string, mixed> */
    private function definition(Report $report): array
    {
        return [
            'key' => $report->key(),
            'group' => $report->group(),
            'title' => $report->title(),
            'description' => $report->description(),
            'date_basis' => $report->dateBasis(),
            'filters' => $report->filters(),
            'groupings' => (object) $report->groupings(),
            'searchable' => $report->searchable() !== [],
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
