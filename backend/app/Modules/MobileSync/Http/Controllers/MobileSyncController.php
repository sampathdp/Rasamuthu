<?php

namespace App\Modules\MobileSync\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Enums\DeviceStatus;
use App\Modules\MobileSync\Models\DeviceAssignment;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Models\SyncBatch;
use App\Modules\MobileSync\Services\DeviceService;
use App\Modules\MobileSync\Services\SyncBatchProcessor;
use App\Modules\MobileSync\Services\SyncHandlerRegistry;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
     * Registered devices with approval status and current representative. Pending devices first.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(DeviceStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $page = MobileDevice::query()
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 50);

        $devices = collect($page->items());

        $assignments = DeviceAssignment::query()
            ->whereIn('mobile_device_id', $devices->pluck('id')->all())
            ->where('assigned_from', '<=', now())
            ->where(fn ($query) => $query->whereNull('assigned_to')->orWhere('assigned_to', '>', now()))
            ->orderByDesc('assigned_from')
            ->get()
            ->unique('mobile_device_id')
            ->keyBy('mobile_device_id');

        $representatives = SalesRepresentative::query()
            ->whereIn('id', $assignments->pluck('sales_representative_id')->unique()->all())
            ->get(['id', 'ulid', 'code', 'name'])
            ->keyBy('id');

        $users = User::query()
            ->whereIn('id', $devices->pluck('registered_by')->merge($devices->pluck('approved_by'))->filter()->unique()->all())
            ->get(['id', 'ulid', 'username', 'name'])
            ->keyBy('id');

        $userRef = fn (mixed $id): ?array => $id !== null && $users->has($id)
            ? ['id' => $users[$id]->ulid, 'username' => $users[$id]->username, 'name' => $users[$id]->name]
            : null;

        return ApiResponse::success(
            $devices->map(function (MobileDevice $device) use ($assignments, $representatives, $userRef): array {
                $assignment = $assignments->get($device->id);
                $representative = $assignment !== null ? $representatives->get($assignment->sales_representative_id) : null;

                return [
                    'id' => $device->ulid,
                    'device_identifier' => $device->device_identifier,
                    'platform' => $device->platform,
                    'model' => $device->model,
                    'os_version' => $device->os_version,
                    'app_version' => $device->app_version,
                    'status' => $device->status->value,
                    'registered_by' => $userRef($device->registered_by),
                    'approved_by' => $userRef($device->approved_by),
                    'approved_at' => $device->approved_at?->toIso8601ZuluString(),
                    'last_seen_at' => $device->last_seen_at?->toIso8601ZuluString(),
                    'last_synced_at' => $device->last_synced_at?->toIso8601ZuluString(),
                    'registered_at' => $device->created_at?->toIso8601ZuluString(),
                    'sales_representative' => $representative !== null
                        ? ['id' => $representative->ulid, 'code' => $representative->code, 'name' => $representative->name]
                        : null,
                ];
            })->values(),
            meta: ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        );
    }

    /**
     * Approve a device and optionally assign it to a sales representative
     * (internal id or public ULID).
     */
    public function approve(Request $request, MobileDevice $device): JsonResponse
    {
        $validated = $request->validate([
            'sales_representative_id' => ['nullable', 'max:26'],
        ]);

        $representativeId = null;
        $reference = isset($validated['sales_representative_id']) ? (string) $validated['sales_representative_id'] : '';
        if ($reference !== '') {
            $representativeId = SalesRepresentative::query()->where(ctype_digit($reference) ? 'id' : 'ulid', $reference)->value('id');
            if ($representativeId === null) {
                throw ValidationException::withMessages(['sales_representative_id' => 'The selected sales representative does not exist.']);
            }
        }

        $device = $this->devices->approve($device, $representativeId !== null ? (int) $representativeId : null);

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
