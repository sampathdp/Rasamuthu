<?php

namespace App\Modules\GPS\Services;

use App\Modules\GPS\Models\GpsLocation;
use Carbon\CarbonImmutable;

/**
 * Stores GPS points idempotently: (mobile_device_id, client_point_id) is unique, so resent
 * points are ignored, as are points stamped more than 10 minutes in the future, outside tracking hours or on the
 * representative's day off. Only coordinates, accuracy, speed, heading and time are kept.
 */
class GpsIngestionService
{
    public const MAX_FUTURE_MINUTES = 10;

    public function __construct(private readonly TrackingSchedule $schedule) {}

    /**
     * @param  list<array<string, mixed>>  $points
     * @return int number of newly stored points
     */
    public function ingest(int $deviceId, ?int $salesRepresentativeId, ?int $syncBatchId, array $points): int
    {
        // A phone clock running far ahead must not put points in the future of the route history.
        $latest = CarbonImmutable::now('UTC')->addMinutes(self::MAX_FUTURE_MINUTES);
        $points = array_values(array_filter($points, fn (array $point): bool => CarbonImmutable::parse($point['recorded_at'])->lessThanOrEqualTo($latest)));
        $points = $this->schedule->allowed($points, $salesRepresentativeId);
        if ($points === []) {
            return 0;
        }

        $rows = array_map(fn (array $point): array => [
            'mobile_device_id' => $deviceId,
            'sales_representative_id' => $salesRepresentativeId,
            'sync_batch_id' => $syncBatchId,
            'client_point_id' => $point['client_point_id'],
            'latitude' => $point['latitude'],
            'longitude' => $point['longitude'],
            'accuracy_meters' => $point['accuracy_meters'] ?? null,
            'speed_mps' => $point['speed_mps'] ?? null,
            'heading_degrees' => $point['heading_degrees'] ?? null,
            'event_type' => $point['event_type'] ?? 'track',
            'recorded_at' => CarbonImmutable::parse($point['recorded_at'])->utc()->toDateTimeString(),
            'received_at' => now(),
        ], $points);

        return GpsLocation::query()->insertOrIgnore($rows);
    }

    /**
     * Deletes points older than the configured retention period (scheduled daily).
     */
    public function purgeExpired(): int
    {
        return GpsLocation::query()
            ->where('recorded_at', '<', now()->subDays((int) config('erp.gps.retention_days')))
            ->limit(50000)
            ->delete();
    }
}
