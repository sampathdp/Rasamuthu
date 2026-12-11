<?php

namespace App\Modules\MobileSync\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Models\SyncBatch;
use App\Modules\MobileSync\Services\DeviceService;
use App\Modules\MobileSync\Services\SyncBatchProcessor;
use App\Modules\MobileSync\Services\SyncHandlerRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @tags Mobile Sync
 */
class MobileSyncController extends Controller
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly SyncBatchProcessor $processor,
        private readonly SyncHandlerRegistry $handlers,
    ) {}

    /**
     * Register (or refresh) this device. New devices start as "pending" until approved.
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_identifier' => ['required', 'string', 'max:100'],
            'platform' => ['required', 'in:android,ios'],
            'model' => ['nullable', 'string', 'max:100'],
            'os_version' => ['nullable', 'string', 'max:30'],
            'app_version' => ['nullable', 'string', 'max:30'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $device = $this->devices->register($user, $validated);

        return ApiResponse::success(['device_id' => $device->ulid, 'status' => $device->status->value], 201);
    }

    /**
     * Approve a device and optionally assign it to a sales representative.
     */
    public function approve(Request $request, MobileDevice $device): JsonResponse
    {
        $validated = $request->validate([
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
        ]);

        $device = $this->devices->approve($device, $validated['sales_representative_id'] ?? null);

        return ApiResponse::success(['device_id' => $device->ulid, 'status' => $device->status->value]);
    }

    public function block(Request $request, MobileDevice $device): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $device = $this->devices->block($device, $validated['reason']);

        return ApiResponse::success(['device_id' => $device->ulid, 'status' => $device->status->value]);
    }

    /**
     * Upload a batch of offline transactions. Safe to retry: identical items are acknowledged
     * as "duplicate" and never applied twice. Requires the X-Device-Id header.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'batch_id' => ['required', 'string', 'size:26'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'items' => ['required', 'array', 'min:1', 'max:'.(int) config('erp.sync.max_batch_items')],
            'items.*.client_transaction_id' => ['required', 'string', 'size:26', 'distinct'],
            'items.*.type' => ['required', 'string', Rule::in($this->handlers->types())],
            'items.*.client_created_at' => ['nullable', 'date'],
            'items.*.payload' => ['required', 'array'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $device = $this->devices->resolveActiveDevice((string) $request->header('X-Device-Id', ''), $user);

        return ApiResponse::success($this->processor->process($user, $device, $validated['batch_id'], $validated['items'], $validated['app_version'] ?? null));
    }

    /**
     * Status of a previously uploaded batch with per-item acknowledgements.
     */
    public function batch(Request $request, SyncBatch $batch): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless((int) $batch->user_id === $user->id || $user->hasPermission('mobile.devices.manage'), 403);

        return ApiResponse::success([
            'batch_id' => $batch->ulid,
            'status' => $batch->status,
            'received_at' => $batch->received_at->toIso8601ZuluString(),
            'completed_at' => $batch->completed_at?->toIso8601ZuluString(),
            'items' => $batch->transactions()->get()->map(fn ($tx): array => [
                'client_transaction_id' => $tx->client_transaction_id,
                'type' => $tx->transaction_type,
                'status' => $tx->status->value,
                'server_reference' => $tx->server_reference,
                'error_code' => $tx->error_code,
                'error_message' => $tx->error_message,
            ]),
        ]);
    }
}
