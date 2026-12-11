<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only access to the audit trail. There are no endpoints to change audit records.
 *
 * @tags Audit
 */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module' => ['nullable', 'string', 'max:50'],
            'event' => ['nullable', 'string', 'max:60'],
            'user_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $page = AuditLog::query()
            ->with('user:id,username,name')
            ->when($validated['module'] ?? null, fn ($q, $m) => $q->where('module', $m))
            ->when($validated['event'] ?? null, fn ($q, $e) => $q->where('event', $e))
            ->when($validated['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d))
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 50);

        return ApiResponse::success(
            collect($page->items())->map(fn (AuditLog $log): array => [
                'id' => $log->ulid,
                'event' => $log->event,
                'module' => $log->module,
                'subject_type' => $log->auditable_type,
                'description' => $log->description,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'user' => $log->user?->username,
                'ip_address' => $log->ip_address,
                'request_id' => $log->request_id,
                'created_at' => $log->created_at->toIso8601ZuluString(),
            ]),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        );
    }
}
