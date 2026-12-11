<?php

namespace App\Modules\Tax\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Tax\Http\Requests\StoreTaxCategoryRequest;
use App\Modules\Tax\Http\Requests\UpdateTaxCategoryRequest;
use App\Modules\Tax\Http\Resources\TaxCategoryResource;
use App\Modules\Tax\Models\TaxCategory;
use App\Modules\Tax\Services\TaxCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Tax - Tax Categories
 */
class TaxCategoryController extends Controller
{
    public function __construct(private readonly TaxCategoryService $categories) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'requires_tax_rate' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = TaxCategory::query();
        foreach (['is_active', 'requires_tax_rate'] as $flag) {
            if (isset($validated[$flag])) {
                $query->where($flag, $request->boolean($flag));
            }
        }
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return TaxCategoryResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreTaxCategoryRequest $request): JsonResponse
    {
        return ApiResponse::success(new TaxCategoryResource($this->categories->create($request->validated())), 201);
    }

    public function show(TaxCategory $taxCategory): TaxCategoryResource
    {
        return new TaxCategoryResource($taxCategory);
    }

    public function update(UpdateTaxCategoryRequest $request, TaxCategory $taxCategory): TaxCategoryResource
    {
        return new TaxCategoryResource($this->categories->update($taxCategory, $request->validated()));
    }

    public function activate(TaxCategory $taxCategory): TaxCategoryResource
    {
        return new TaxCategoryResource($this->categories->setActive($taxCategory, true));
    }

    public function deactivate(TaxCategory $taxCategory): TaxCategoryResource
    {
        return new TaxCategoryResource($this->categories->setActive($taxCategory, false));
    }
}
