<?php

namespace App\Modules\GPS\Services;

use App\Modules\Core\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When representatives may be tracked: a daily window in the business timezone, except on
 * the dates marked as their day off.
 */
class TrackingSchedule
{
    public function start(): string
    {
        return (string) config('erp.gps.tracking_start');
    }

    public function end(): string
    {
        return (string) config('erp.gps.tracking_end');
    }

    public function isWithinHours(CarbonImmutable $moment): bool
    {
        $time = $moment->setTimezone(BusinessClock::timezone())->format('H:i');

        return $time >= $this->start() && $time < $this->end();
    }

    /**
     * @return Collection<int, string> dates (Y-m-d) from $from onwards, ascending
     */
    public function daysOff(int $representativeId, string $from): Collection
    {
        return DB::table('sales_representative_days_off')
            ->where('sales_representative_id', $representativeId)
            ->where('off_date', '>=', $from)
            ->orderBy('off_date')
            ->pluck('off_date')
            ->map(fn (string $date): string => substr($date, 0, 10));
    }

    /**
     * Keeps only the points recorded inside working hours on a working day.
     *
     * @param  list<array<string, mixed>>  $points
     * @return list<array<string, mixed>>
     */
    public function allowed(array $points, ?int $representativeId): array
    {
        $recorded = array_map(fn (array $point): CarbonImmutable => CarbonImmutable::parse($point['recorded_at'])->setTimezone(BusinessClock::timezone()), $points);
        if ($recorded === []) {
            return [];
        }

        $daysOff = $representativeId === null
            ? collect()
            : $this->daysOff($representativeId, min($recorded)->toDateString());

        return array_values(array_filter(
            $points,
            fn (int $index): bool => $this->isWithinHours($recorded[$index]) && ! $daysOff->contains($recorded[$index]->toDateString()),
            ARRAY_FILTER_USE_KEY,
        ));
    }
}
