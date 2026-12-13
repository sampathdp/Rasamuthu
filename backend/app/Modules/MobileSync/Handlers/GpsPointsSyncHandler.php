<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\GPS\Services\GpsIngestionService;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;

class GpsPointsSyncHandler implements SyncHandler
{
    public function __construct(private readonly GpsIngestionService $gps) {}

    public function type(): string
    {
        return 'gps_points';
    }

    public function requiredPermission(): string
    {
        return 'mobile.sync';
    }

    public function rules(): array
    {
        $max = (int) config('erp.sync.max_gps_points_per_item');

        return [
            'points' => ['required', 'array', 'min:1', "max:{$max}"],
            'points.*.client_point_id' => ['required', 'string', 'size:26'],
            'points.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'points.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'points.*.accuracy_meters' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'points.*.speed_mps' => ['nullable', 'numeric', 'min:0', 'max:200'],
            'points.*.heading_degrees' => ['nullable', 'integer', 'between:0,359'],
            'points.*.event_type' => ['nullable', 'in:track,check_in,invoice,receipt'],
            'points.*.recorded_at' => ['required', 'date'],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $stored = $this->gps->ingest($context->device->id, $context->salesRepresentativeId, $context->batch->id, $payload['points']);

        return new SyncResult('gps_points', null, "{$stored} point(s)");
    }
}
