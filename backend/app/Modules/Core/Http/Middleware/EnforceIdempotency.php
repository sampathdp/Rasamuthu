<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Exceptions\IdempotencyConflictException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Retry-safe write endpoints via the "Idempotency-Key" request header.
 *
 * The first request with a key is processed and its response stored; a retry with the same
 * key and identical payload receives the stored response (header Idempotent-Replayed: true)
 * without executing the action again. Reusing a key for a different payload is rejected.
 * Only successful (2xx) responses are stored; any failure releases the key so the client can
 * retry once the problem is fixed (a failed request changed nothing).
 *
 * Usage: ->middleware('idempotent') (optional header) or 'idempotent:required'.
 */
class EnforceIdempotency
{
    private const STALE_AFTER_SECONDS = 300;

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $key = (string) $request->header('Idempotency-Key', '');
        $user = $request->user();

        if ($key === '' || $user === null) {
            if ($mode === 'required') {
                return ApiResponse::error('IDEMPOTENCY_KEY_REQUIRED', 'The Idempotency-Key header is required for this operation.', 428);
            }

            return $next($request);
        }

        if (strlen($key) > 100 || preg_match('/^[A-Za-z0-9_\-:.]+$/', $key) !== 1) {
            return ApiResponse::error('IDEMPOTENCY_KEY_INVALID', 'The Idempotency-Key header is invalid.', 422);
        }

        $hash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent());

        $inserted = IdempotencyKey::query()->insertOrIgnore([
            'user_id' => $user->getAuthIdentifier(),
            'idempotency_key' => $key,
            'request_method' => $request->method(),
            'request_path' => mb_substr($request->path(), 0, 255),
            'request_hash' => $hash,
            'expires_at' => now()->addHours(config('erp.idempotency.ttl_hours')),
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;

        /** @var IdempotencyKey $record */
        $record = IdempotencyKey::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('idempotency_key', $key)
            ->firstOrFail();

        if (! $inserted) {
            if (! hash_equals($record->request_hash, $hash)) {
                throw IdempotencyConflictException::payloadMismatch();
            }

            if ($record->completed_at !== null) {
                return (new JsonResponse($record->response_body, (int) $record->response_status))
                    ->header('Idempotent-Replayed', 'true');
            }

            if ($record->updated_at !== null && $record->updated_at->diffInSeconds(now()) < self::STALE_AFTER_SECONDS) {
                throw IdempotencyConflictException::inProgress();
            }

            $record->touch();
        }

        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            $record->delete();
            throw $exception;
        }

        if (! $response->isSuccessful()) {
            $record->delete();

            return $response;
        }

        $record->forceFill([
            'response_status' => $response->getStatusCode(),
            'response_body' => json_decode((string) $response->getContent(), true),
            'completed_at' => now(),
        ])->save();

        return $response;
    }
}
