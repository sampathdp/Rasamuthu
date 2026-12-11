<?php

namespace App\Modules\GPS\Services;

use App\Modules\GPS\Models\GpsLocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stores GPS points idempotently: (mobile_device_id, client_point_id) is unique, so resent
 * points are ignored. Only coordinates, accuracy, speed, heading and time are kept.
 */
class GpsIngestionService
{
    /**
     * @param  list<array<string, mixed>>  $points
     * @return int number of newly stored points
     */
    public function ingest(int $deviceId, ?int $salesRepresentativeId, ?int $syncBatchId, array $points): int
    {
        $vehicleId = $salesRepresentativeId !== null
            ? DB::table('vehicle_assignments')
                ->where('sales_representative_id', $salesRepresentativeId)
                ->where('assigned_from', '<=', now())
                ->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', '>', now()))
                ->orderByDesc('assigned_from')
                ->value('vehicle_id')
            : null;

        $rows = array_map(fn (array $point): array => [
            'mobile_device_id' => $deviceId,
            'sales_representative_id' => $salesRepresentativeId,
            'vehicle_id' => $vehicleId,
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
