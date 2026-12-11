<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Pricing\Data\DiscountCheck;
use App\Modules\Pricing\Models\DiscountLimit;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Validates sales-line discounts against the configured discount limits.
 *
 * A limit applies when it is active, the date is inside its window and every scope it sets
 * (product, customer, customer category) matches the line. EVERY applicable limit must be
 * respected, so the strictest one decides; no priority between limits is assumed.
 *
 * With no applicable limit the discount is not restricted (Phase 1 behaviour): limits are a
 * business decision and none are seeded. A user holding "sales.discounts.override" may exceed a
 * limit; the override is audited.
 */
class DiscountPolicyService
{
    public const OVERRIDE_PERMISSION = 'sales.discounts.override';

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @return list<DiscountLimit>
     */
    public function applicableLimits(int $productId, ?Customer $customer, string $date): array
    {
        return array_values(DiscountLimit::query()
            ->where('is_active', true)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->where(fn ($query) => $query->whereNull('product_id')->orWhere('product_id', $productId))
            ->where(fn ($query) => $query->whereNull('customer_id')->orWhere('customer_id', $customer?->id))
            ->where(fn ($query) => $query->whereNull('customer_category_id')->orWhere('customer_category_id', $customer?->customer_category_id))
            ->orderBy('code')
            ->get()
            ->all());
    }

    public function check(string $grossAmount, string $discountAmount, int $productId, ?Customer $customer, string $date): DiscountCheck
    {
        $gross = Decimal::money($grossAmount);
        $discount = Decimal::money($discountAmount);
        $percent = $gross->isZero() ? Decimal::of(0)->toScale(4) : $discount->multipliedBy(100)->dividedBy($gross, 4, RoundingMode::HalfUp);

        $limits = $discount->isZero() ? [] : $this->applicableLimits($productId, $customer, $date);
        $violations = [];
        foreach ($limits as $limit) {
            if ($limit->max_discount_percent !== null && $percent->isGreaterThan($limit->max_discount_percent)) {
                $violations[] = $this->violation($limit, 'percent_exceeded');
            } elseif ($limit->max_discount_amount !== null && $discount->isGreaterThan($limit->max_discount_amount)) {
                $violations[] = $this->violation($limit, 'amount_exceeded');
            }
        }

        return new DiscountCheck((string) $gross, (string) $discount, (string) $percent, $limits, $violations);
    }

    /**
     * Throws DISCOUNT_LIMIT_EXCEEDED unless the line is within every applicable limit or the
     * current user may override limits (the override is audited against $subject).
     */
    public function assertWithinLimits(DiscountCheck $check, string $productCode, ?Model $subject = null): void
    {
        if ($check->withinLimits()) {
            return;
        }

        $user = Auth::user();
        if ($user instanceof User && $user->hasPermission(self::OVERRIDE_PERMISSION)) {
            $this->auditLogger->record('discount_limit_overridden', 'sales', $subject, newValues: [
                'product' => $productCode,
                'discount_amount' => $check->discountAmount,
                'discount_percent' => $check->discountPercent,
                'violations' => $check->violations,
            ]);

            return;
        }

        throw new BusinessRuleException('DISCOUNT_LIMIT_EXCEEDED', "The discount on {$productCode} exceeds the configured discount limit.", [
            'product' => $productCode,
            'discount_amount' => $check->discountAmount,
            'discount_percent' => $check->discountPercent,
            'violations' => $check->violations,
        ]);
    }

    /**
     * @return array{limit: string, max_discount_percent: string|null, max_discount_amount: string|null, reason: string}
     */
    private function violation(DiscountLimit $limit, string $reason): array
    {
        return [
            'limit' => $limit->code,
            'max_discount_percent' => $limit->max_discount_percent !== null ? (string) $limit->max_discount_percent : null,
            'max_discount_amount' => $limit->max_discount_amount !== null ? (string) $limit->max_discount_amount : null,
            'reason' => $reason,
        ];
    }
}
