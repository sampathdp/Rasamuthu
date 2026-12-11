<?php

namespace App\Modules\GPS\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @tags GPS
 */
class GpsController extends Controller
{
    /**
     * Route history of a sales representative for one business day (Asia/Colombo).
     */
    public function routeHistory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_representative_id' => ['required', 'integer', 'exists:sales_representatives,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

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
}
