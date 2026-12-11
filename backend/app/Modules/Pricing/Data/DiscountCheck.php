<?php

namespace App\Modules\Pricing\Data;

use App\Modules\Pricing\Models\DiscountLimit;

/**
 * Result of checking one sales line's discount against the configured discount limits.
 */
final readonly class DiscountCheck
{
    /**
     * @param  list<DiscountLimit>  $applicableLimits
     * @param  list<array{limit: string, max_discount_percent: string|null, max_discount_amount: string|null, reason: string}>  $violations
     */
    public function __construct(
        public string $grossAmount,
        public string $discountAmount,
        public string $discountPercent,
        public array $applicableLimits,
        public array $violations,
    ) {}

    public function withinLimits(): bool
    {
        return $this->violations === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gross_amount' => $this->grossAmount,
            'discount_amount' => $this->discountAmount,
            'discount_percent' => $this->discountPercent,
            'limits_configured' => $this->applicableLimits !== [],
            'within_limits' => $this->withinLimits(),
            'applicable_limits' => array_map(fn (DiscountLimit $limit): array => [
                'id' => $limit->ulid,
                'code' => $limit->code,
                'max_discount_percent' => $limit->max_discount_percent !== null ? (string) $limit->max_discount_percent : null,
                'max_discount_amount' => $limit->max_discount_amount !== null ? (string) $limit->max_discount_amount : null,
            ], $this->applicableLimits),
            'violations' => $this->violations,
        ];
    }
}
