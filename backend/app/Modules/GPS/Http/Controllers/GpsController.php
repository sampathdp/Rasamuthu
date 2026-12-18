<?php

namespace App\Modules\GPS\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\GPS\Services\GpsMonitoringService;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRoute;
use App\Modules\Representatives\Models\SalesRouteSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GPS monitoring for authorised ERP users ("gps.view"; the sales representative role does not
 * hold it). Data is what devices recorded and uploaded through mobile sync; it is not live
 * real-time tracking.
 *
 * @tags GPS
 */
class GpsController extends Controller
{
    public function __construct(private readonly GpsMonitoringService $monitoring) {}

    /**
     * Route history of a sales representative for one business day (Asia/Colombo).
     *
     * @deprecated Use GET /gps/history, which takes public ids and returns gaps and the planned route.
     */
    public function routeHistory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_representative_id' => ['required', 'integer', 'exists:sales_representatives,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        // Not found for a branch-locked user when the representative is of another branch.
        SalesRepresentative::query()->findOrFail($validated['sales_representative_id']);

        $start = CarbonImmutable::parse($validated['date'], BusinessClock::timezone())->startOfDay()->utc();
        $end = $start->addDay();

        $points = DB::table('gps_locations')
            ->where('sales_representative_id', $validated['sales_representative_id'])
            ->where('recorded_at', '>=', $start)
            ->where('recorded_at', '<', $end)
            ->orderBy('recorded_at')
            ->limit(20000)
            ->get(['latitude', 'longitude', 'accuracy_meters', 'speed_mps', 'event_type', 'recorded_at']);

        return ApiResponse::success([
            'date' => $validated['date'],
            'timezone' => BusinessClock::timezone(),
            'point_count' => $points->count(),
            'points' => $points,
        ]);
    }

    /**
     * Latest reported location, last received time, accuracy and tracking status per active
     * representative. tracking_status: reporting (last point within stale_minutes, default 15),
     * stale, or no_data. The route filter uses today's visiting-day schedules.
     */
    public function latest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'string', 'size:26', 'exists:branches,ulid'],
            'sales_representative_id' => ['nullable', 'string', 'size:26', 'exists:sales_representatives,ulid'],
            'sales_route_id' => ['nullable', 'string', 'size:26', 'exists:sales_routes,ulid'],
            'stale_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        return ApiResponse::success($this->monitoring->latest([
            'branch_id' => isset($validated['branch_id']) ? (int) DB::table('branches')->where('ulid', $validated['branch_id'])->value('id') : null,
            'sales_representative_id' => isset($validated['sales_representative_id']) ? (int) SalesRepresentative::query()->where('ulid', $validated['sales_representative_id'])->value('id') : null,
            'sales_route_id' => isset($validated['sales_route_id']) ? (int) SalesRoute::query()->where('ulid', $validated['sales_route_id'])->value('id') : null,
            'stale_minutes' => isset($validated['stale_minutes']) ? (int) $validated['stale_minutes'] : null,
        ]), meta: ['generated_at' => now()->toIso8601ZuluString()]);
    }

    /**
     * GPS points of one representative for one business day, with summary (first/last time,
     * distance, average accuracy, gaps longer than gap_minutes) and the planned route.
     * Give sales_representative_id, or sales_route_id to use the representative
     * scheduled on that route on that weekday.
     */
    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'sales_representative_id' => ['nullable', 'required_without:sales_route_id', 'string', 'size:26', 'exists:sales_representatives,ulid'],
            'sales_route_id' => ['nullable', 'string', 'size:26', 'exists:sales_routes,ulid'],
            'gap_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
        ]);

        $representative = isset($validated['sales_representative_id'])
            ? SalesRepresentative::query()->where('ulid', $validated['sales_representative_id'])->firstOrFail()
            : $this->scheduledRepresentative($validated);

        return ApiResponse::success($this->monitoring->history($representative, $validated['date'], (int) ($validated['gap_minutes'] ?? 5)));
    }

    /**
     * The signed-in representative's own road-matched route for one business day (mobile app).
     * Only the caller's own data is returned; other representatives cannot be requested.
     */
    public function myRoute(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $representative = SalesRepresentative::query()->withoutGlobalScopes()->where('user_id', $request->user()->id)->first();
        if ($representative === null) {
            throw new BusinessRuleException('NOT_A_REPRESENTATIVE', 'Your account is not linked to a sales representative.', status: 404);
        }
        $start = CarbonImmutable::parse($validated['date'], BusinessClock::timezone())->startOfDay();

        return ApiResponse::success(['date' => $validated['date'], 'matched_route' => $this->monitoring->matchedRoute($representative->id, $start, $start->addDay())]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function scheduledRepresentative(array $validated): SalesRepresentative
    {
        $date = (string) $validated['date'];
        $schedule = SalesRouteSchedule::query()->with('salesRepresentative')
            ->effectiveOn($date)
            ->whereHas('salesRepresentative')
            ->where('day_of_week', CarbonImmutable::parse($date)->dayOfWeekIso)
            ->when($validated['sales_route_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('salesRoute', fn ($r) => $r->where('ulid', $ulid)))
            ->first();

        if ($schedule === null) {
            throw new BusinessRuleException('NO_SCHEDULE', 'No representative was scheduled on that route on that date. Choose a representative instead.', status: 404);
        }

        return $schedule->salesRepresentative;
    }
}
