<?php

namespace App\Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Products\Http\Requests\StoreProductCategoryRequest;
use App\Modules\Products\Http\Requests\UpdateProductCategoryRequest;
use App\Modules\Products\Http\Resources\ProductCategoryResource;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Products\Services\ProductCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Master Data - Product Categories
 */
class ProductCategoryController extends Controller
{
    private const RELATIONS = ['parent', 'revenueAccount', 'cogsAccount', 'inventoryAccount'];

    public function __construct(private readonly ProductCategoryService $categories) {}

    /**
     * List categories. "parent_id" filters children of a category; "root_only" lists top-level categories.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'created_at'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'parent_id' => ['nullable', 'string', 'size:26'],
            'root_only' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = ProductCategory::query()->with(self::RELATIONS)
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($validated['parent_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('parent', fn ($p) => $p->where('ulid', $ulid)))
            ->when($request->boolean('root_only'), fn ($q) => $q->whereNull('parent_id'));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');

        return ProductCategoryResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreProductCategoryRequest $request): JsonResponse
    {
        $category = $this->categories->create($request->payload());

        return ApiResponse::success(new ProductCategoryResource($category->load(self::RELATIONS)), 201);
    }

    public function show(ProductCategory $productCategory): ProductCategoryResource
    {
        return new ProductCategoryResource($productCategory->load(self::RELATIONS));
    }

    public function update(UpdateProductCategoryRequest $request, ProductCategory $productCategory): ProductCategoryResource
    {
        return new ProductCategoryResource($this->categories->update($productCategory, $request->payload())->load(self::RELATIONS));
    }

    public function activate(ProductCategory $productCategory): ProductCategoryResource
    {
        return new ProductCategoryResource($this->categories->setActive($productCategory, true)->load(self::RELATIONS));
    }

    public function deactivate(ProductCategory $productCategory): ProductCategoryResource
    {
        return new ProductCategoryResource($this->categories->setActive($productCategory, false)->load(self::RELATIONS));
    }

    /**
     * Archive a category no product or child category uses (409 RECORD_IN_USE otherwise).
     */
    public function destroy(ProductCategory $productCategory): JsonResponse
    {
        $this->categories->archive($productCategory);

        return ApiResponse::success(['archived' => true]);
    }
}
