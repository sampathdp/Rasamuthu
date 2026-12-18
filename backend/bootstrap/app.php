<?php

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\Middleware\AssignRequestId;
use App\Modules\Core\Http\Middleware\EnforceIdempotency;
use App\Modules\Core\Http\Middleware\LogApiRequest;
use App\Modules\Core\Models\IdempotencyKey;
use App\Modules\GPS\Services\GpsIngestionService;
use App\Modules\Identity\Http\Middleware\EnsurePasswordChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['idempotent' => EnforceIdempotency::class, 'password.changed' => EnsurePasswordChanged::class]);
        $middleware->api(prepend: [AssignRequestId::class], append: [LogApiRequest::class]);
    })
    ->withSchedule(function (): void {
        Schedule::command('erp:inventory-reconcile')->dailyAt('01:30')->timezone('Asia/Colombo')->onOneServer()->withoutOverlapping();
        Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();
        Schedule::call(fn () => IdempotencyKey::query()->where('expires_at', '<', now())->delete())
            ->name('erp:prune-idempotency-keys')->hourly()->onOneServer();
        Schedule::command('erp:gps-match-routes')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        Schedule::call(fn () => app(GpsIngestionService::class)->purgeExpired())
            ->name('erp:purge-expired-gps')->dailyAt('02:00')->timezone('Asia/Colombo')->onOneServer();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->dontReport([BusinessRuleException::class]);

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            return match (true) {
                $e instanceof ValidationException => ApiResponse::error('VALIDATION_FAILED', $e->getMessage(), 422, $e->errors()),
                $e instanceof BusinessRuleException => ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->context),
                $e instanceof AuthenticationException => ApiResponse::error('UNAUTHENTICATED', 'Authentication is required.', 401),
                $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => ApiResponse::error('FORBIDDEN', 'You do not have permission to perform this action.', 403),
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => ApiResponse::error('NOT_FOUND', 'The requested resource was not found.', 404),
                $e instanceof ThrottleRequestsException => ApiResponse::error('TOO_MANY_REQUESTS', 'Too many requests. Please slow down.', 429),
                $e instanceof QueryException && $e->getCode() === '45000' => ApiResponse::error('INTEGRITY_GUARD', 'The operation was blocked by a data integrity rule.', 409),
                $e instanceof QueryException && ($e->errorInfo[1] ?? null) === 1062 => ApiResponse::error('DUPLICATE_RECORD', 'A record with the same unique value already exists.', 409),
                $e instanceof QueryException && in_array($e->getCode(), ['40001', 'HY000'], true) && in_array($e->errorInfo[1] ?? null, [1213, 1205], true) => ApiResponse::error('CONCURRENCY_CONFLICT', 'The record was being changed by another request. Please retry.', 409),
                $e instanceof HttpExceptionInterface => ApiResponse::error('HTTP_ERROR', $e->getMessage() ?: 'Request failed.', $e->getStatusCode()),
                default => ApiResponse::error('SERVER_ERROR', config('app.debug') ? $e->getMessage() : 'An unexpected error occurred.', 500),
            };
        });
    })->create();
