<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Pricing\Models\DiscountLimit;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for discount limits. Limits never change posted invoices (they only validate
 * new drafts); every change is audited.
 */
class DiscountLimitService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): DiscountLimit
    {
        return DB::transaction(function () use ($data): DiscountLimit {
            $limit = new DiscountLimit($data + ['is_active' => true]);
            $this->assertValid($limit);
            $limit->save();
            $this->auditLogger->record('discount_limit_created', 'pricing', $limit, newValues: $limit->only([
                'code', 'name', 'product_id', 'customer_id', 'customer_category_id', 'max_discount_percent', 'max_discount_amount', 'effective_from', 'effective_to',
            ]));

            return $limit;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(DiscountLimit $limit, array $data): DiscountLimit
    {
        return DB::transaction(function () use ($limit, $data): DiscountLimit {
            /** @var DiscountLimit $limit */
            $limit = DiscountLimit::query()->lockForUpdate()->findOrFail($limit->id);
            $limit->fill($data);
            $this->assertValid($limit);
            if ($limit->isDirty()) {
                $this->auditLogger->recordModelChanges('discount_limit_updated', 'pricing', $limit);
                $limit->save();
            }

            return $limit;
        });
    }

    public function setActive(DiscountLimit $limit, bool $active): DiscountLimit
    {
        return DB::transaction(function () use ($limit, $active): DiscountLimit {
            /** @var DiscountLimit $limit */
            $limit = DiscountLimit::query()->lockForUpdate()->findOrFail($limit->id);
            if ($limit->is_active !== $active) {
                $limit->is_active = $active;
                $this->auditLogger->recordModelChanges($active ? 'discount_limit_activated' : 'discount_limit_deactivated', 'pricing', $limit);
                $limit->save();
            }

            return $limit;
        });
    }

    private function assertValid(DiscountLimit $limit): void
    {
        if ($limit->max_discount_percent === null && $limit->max_discount_amount === null) {
            throw new BusinessRuleException('DISCOUNT_LIMIT_EMPTY', 'A discount limit needs a maximum percentage, a maximum amount, or both.');
        }
        if ($limit->effective_to !== null && $limit->effective_to->lessThan($limit->effective_from)) {
            throw new BusinessRuleException('INVALID_EFFECTIVE_DATES', 'The end date cannot be before the start date.');
        }
    }
}
