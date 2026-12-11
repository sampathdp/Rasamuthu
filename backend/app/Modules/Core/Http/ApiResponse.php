<?php

namespace App\Modules\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;

/**
 * Standard API envelope.
 *
 * Success:  { "data": ..., "meta": {...}? }      (API Resources produce the same shape)
 * Error:    { "message": "...", "error": { "code": "...", "details": {...} }, "request_id": "..." }
 */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(mixed $data, int $status = 200, array $meta = []): JsonResponse
    {
        $body = ['data' => $data];
        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return new JsonResponse($body, $status);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $error = ['code' => $code];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return new JsonResponse([
            'message' => $message,
            'error' => $error,
            'request_id' => Context::get('request_id'),
        ], $status);
    }
}
