<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Core\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only access to the audit trail. There are no endpoints to change audit records.
 *
 * @tags Audit
 */
class AuditLogController extends Controller
{
    /**
     * List audit records, newest first.
     *
     * `date_from` and `date_to` are business-calendar days (inclusive). `user_id` takes the
     * user's public id or internal id. `search` matches the description. `meta.modules` and
     * `meta.events` list the values available for the filters.
     */
    public function index(Request $request): JsonResponse
    {
        PublicIdInput::toInternalIds($request, ['user_id' => 'users']);
        $validated = $request->validate([
            'module' => ['nullable', 'string', 'max:50'],
            'event' => ['nullable', 'string', 'max:60'],
            'user_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $page = AuditLog::query()
            ->with('user:id,ulid,username,name')
            ->when($validated['module'] ?? null, fn ($q, $m) => $q->where('module', $m))
            ->when($validated['event'] ?? null, fn ($q, $e) => $q->where('event', $e))
            ->when($validated['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->when($validated['search'] ?? null, fn ($q, string $s) => $q->where('description', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $this->startOfBusinessDay($d)))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', $this->startOfBusinessDay($d)->addDay()))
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
                'user_detail' => $log->user ? ['id' => $log->user->ulid, 'username' => $log->user->username, 'name' => $log->user->name] : null,
                'ip_address' => $log->ip_address,
                'request_id' => $log->request_id,
                'created_at' => $log->created_at->toIso8601ZuluString(),
            ]),
            meta: [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
                'modules' => AuditLog::query()->distinct()->orderBy('module')->pluck('module')->all(),
                'events' => AuditLog::query()->distinct()->orderBy('event')->pluck('event')->all(),
            ],
        );
    }

    /**
     * Start of a business-calendar day, in UTC (timestamps are stored in UTC).
     */
    private function startOfBusinessDay(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, BusinessClock::timezone())->startOfDay()->utc();
    }
}
