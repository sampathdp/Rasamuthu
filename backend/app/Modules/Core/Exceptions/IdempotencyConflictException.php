<?php

namespace App\Modules\Core\Exceptions;

/**
 * The same idempotency key was reused with a different request, or the original request
 * is still being processed.
 */
class IdempotencyConflictException extends BusinessRuleException
{
    public static function payloadMismatch(): self
    {
        return new self('IDEMPOTENCY_KEY_REUSED', 'This idempotency key was already used for a different request.', status: 422);
    }

    public static function inProgress(): self
    {
        return new self('IDEMPOTENCY_REQUEST_IN_PROGRESS', 'A request with this idempotency key is still being processed.', status: 409);
    }
}
