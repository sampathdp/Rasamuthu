<?php

namespace App\Modules\Representatives\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\GPS\Services\TrackingSchedule;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @tags Master Data - Sales Representatives
 */
class RepresentativeDayOffController extends Controller
{
    public function __construct(private readonly TrackingSchedule $schedule) {}

    /**
     * Days off from today onwards. The representative is not tracked on these dates.
     */
    public function index(SalesRepresentative $salesRepresentative): JsonResponse
    {
        return $this->listFor($salesRepresentative);
    }

    public function store(Request $request, SalesRepresentative $salesRepresentative): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.BusinessClock::todayString()],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        DB::table('sales_representative_days_off')->updateOrInsert(
            ['sales_representative_id' => $salesRepresentative->id, 'off_date' => $validated['date']],
            ['note' => $validated['note'] ?? null, 'created_by' => $request->user()?->id],
        );

        return $this->listFor($salesRepresentative, 201);
    }

    public function destroy(SalesRepresentative $salesRepresentative, string $date): JsonResponse
    {
        DB::table('sales_representative_days_off')
            ->where('sales_representative_id', $salesRepresentative->id)
            ->where('off_date', $date)
            ->where('off_date', '>=', BusinessClock::todayString())
            ->delete();

        return $this->listFor($salesRepresentative);
    }

    private function listFor(SalesRepresentative $representative, int $status = 200): JsonResponse
    {
        $days = DB::table('sales_representative_days_off')
            ->where('sales_representative_id', $representative->id)
            ->where('off_date', '>=', BusinessClock::todayString())
            ->orderBy('off_date')
            ->get(['off_date', 'note'])
            ->map(fn (object $day): array => ['date' => substr($day->off_date, 0, 10), 'note' => $day->note]);

        return ApiResponse::success([
            'tracking_start' => $this->schedule->start(),
            'tracking_end' => $this->schedule->end(),
            'days_off' => $days->all(),
        ], $status);
    }
}
