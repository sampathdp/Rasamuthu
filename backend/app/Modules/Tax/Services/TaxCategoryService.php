<?php

namespace App\Modules\Tax\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Database\ReferenceGuard;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Tax\Models\TaxCategory;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for tax categories. No category is assumed beyond the seeded STANDARD,
 * ZERO_RATED and EXEMPT; product assignments are a business decision.
 *
 * "requires_tax_rate" states that the category must have an approved rate in effect; when it
 * has none, tax calculation fails instead of producing zero tax. Turning it on is how the
 * business opts out of the Phase 1 "no rate means no tax" behaviour for a category.
 */
class TaxCategoryService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly ReferenceGuard $references,
        private readonly TaxCalculator $calculator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TaxCategory
    {
        return DB::transaction(function () use ($data): TaxCategory {
            $category = TaxCategory::query()->create($data + ['is_active' => true])->refresh();
            $this->auditLogger->record('tax_category_created', 'tax', $category, newValues: $category->only(array_keys($data)));

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(TaxCategory $category, array $data): TaxCategory
    {
        return DB::transaction(function () use ($category, $data): TaxCategory {
            /** @var TaxCategory $category */
            $category = TaxCategory::query()->lockForUpdate()->findOrFail($category->id);
            $category->fill($data);

            if ($category->isDirty('code') && ($usedIn = $this->references->usages('tax_categories', (int) $category->id)) !== []) {
                throw new BusinessRuleException('TAX_CATEGORY_IN_USE', "Tax category {$category->getOriginal('code')} is in use; its code can no longer change.", ['used_in' => $usedIn], 409);
            }

            if ($category->isDirty()) {
                $this->auditLogger->recordModelChanges('tax_category_updated', 'tax', $category);
                $category->save();
                $this->calculator->flushCache();
            }

            return $category;
        });
    }

    public function setActive(TaxCategory $category, bool $active): TaxCategory
    {
        return DB::transaction(function () use ($category, $active): TaxCategory {
            /** @var TaxCategory $category */
            $category = TaxCategory::query()->lockForUpdate()->findOrFail($category->id);
            if ($category->is_active !== $active) {
                $category->is_active = $active;
                $this->auditLogger->recordModelChanges($active ? 'tax_category_activated' : 'tax_category_deactivated', 'tax', $category);
                $category->save();
            }

            return $category;
        });
    }
}
