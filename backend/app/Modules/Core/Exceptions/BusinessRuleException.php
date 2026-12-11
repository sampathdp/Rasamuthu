<?php

namespace App\Modules\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A request was understood but violates a business rule (e.g. unbalanced journal,
 * insufficient stock, closed accounting period). Rendered as HTTP 422 with a stable
 * machine-readable error code.
 */
class BusinessRuleException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        public readonly int $status = 422,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
