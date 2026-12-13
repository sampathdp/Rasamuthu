<?php

namespace App\Modules\Products\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Database\ReferenceGuard;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Products\Models\ProductCategory;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for product categories.
 */
class ProductCategoryService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly ReferenceGuard $references,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ProductCategory
    {
        return DB::transaction(function () use ($data): ProductCategory {
            $data = $this->numbers->withMasterCode($data, 'product_category', 'product_categories');
            $category = ProductCategory::query()->create($data + ['is_active' => true])->refresh();
            $this->auditLogger->record('product_category_created', 'master_data', $category, newValues: $category->only(array_keys($data)));

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ProductCategory $category, array $data): ProductCategory
    {
        return DB::transaction(function () use ($category, $data): ProductCategory {
            $category->fill($data);
            if ($category->isDirty('parent_id') && $category->parent_id !== null) {
                $this->assertNoCycle($category, (int) $category->parent_id);
            }
            if ($category->isDirty()) {
                $this->auditLogger->recordModelChanges('product_category_updated', 'master_data', $category);
                $category->save();
            }

            return $category;
        });
    }

    public function setActive(ProductCategory $category, bool $active): ProductCategory
    {
        return DB::transaction(function () use ($category, $active): ProductCategory {
            if ($category->is_active === $active) {
                return $category;
            }
            $category->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'product_category_activated' : 'product_category_deactivated', 'master_data', $category);
            $category->save();

            return $category;
        });
    }

    /**
     * Archives (soft-deletes) a category that no product and no child category uses.
     */
    public function archive(ProductCategory $category): void
    {
        DB::transaction(function () use ($category): void {
            $usedIn = $this->references->usages('product_categories', (int) $category->id);
            if ($usedIn !== []) {
                throw new BusinessRuleException('RECORD_IN_USE', "Category {$category->code} is in use and cannot be archived. Deactivate it instead.", ['used_in' => $usedIn], 409);
            }

            $this->auditLogger->record('product_category_archived', 'master_data', $category, $category->only(['code', 'name']));
            $category->delete();
        });
    }

    private function assertNoCycle(ProductCategory $category, int $parentId): void
    {
        $seen = [];
        $current = $parentId;
        while ($current !== 0) {
            if ($current === (int) $category->id || isset($seen[$current])) {
                throw new BusinessRuleException('CATEGORY_HIERARCHY_CYCLE', 'A category cannot be its own parent or the parent of one of its ancestors.');
            }
            $seen[$current] = true;
            $current = (int) DB::table('product_categories')->where('id', $current)->value('parent_id');
        }
    }
}
