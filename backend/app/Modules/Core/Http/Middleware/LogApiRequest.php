<?php

namespace App\Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Structured access log for API calls (channel "api"). Request bodies are never logged
 * because they may contain credentials or payment details.
 */
class LogApiRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $response = $next($request);

        if (config('erp.logging.api_requests')) {
            Log::channel('api')->info('api.request', [
                'method' => $request->method(),
                'path' => $request->path(),
                'status' => $response->getStatusCode(),
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
                'user_id' => $request->user()?->getAuthIdentifier(),
                'ip' => $request->ip(),
                'device' => $request->header('X-Device-Id'),
            ]);
        }

        return $response;
    }
}
