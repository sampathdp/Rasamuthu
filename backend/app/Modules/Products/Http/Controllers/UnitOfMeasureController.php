<?php

namespace App\Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Products\Http\Requests\StoreUnitOfMeasureRequest;
use App\Modules\Products\Http\Requests\UpdateUnitOfMeasureRequest;
use App\Modules\Products\Http\Resources\UnitOfMeasureResource;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Products\Services\UnitOfMeasureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Master Data - Units of Measure
 */
class UnitOfMeasureController extends Controller
{
    public function __construct(private readonly UnitOfMeasureService $units) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'uom_category'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'uom_category' => ['nullable', 'string', 'max:20'],
        ]));

        $query = UnitOfMeasure::query()
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($validated['uom_category'] ?? null, fn ($q, string $category) => $q->where('uom_category', $category));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return UnitOfMeasureResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreUnitOfMeasureRequest $request): JsonResponse
    {
        return ApiResponse::success(new UnitOfMeasureResource($this->units->create($request->validated())), 201);
    }

    public function show(UnitOfMeasure $unitOfMeasure): UnitOfMeasureResource
    {
        return new UnitOfMeasureResource($unitOfMeasure);
    }

    public function update(UpdateUnitOfMeasureRequest $request, UnitOfMeasure $unitOfMeasure): UnitOfMeasureResource
    {
        return new UnitOfMeasureResource($this->units->update($unitOfMeasure, $request->validated()));
    }

    public function activate(UnitOfMeasure $unitOfMeasure): UnitOfMeasureResource
    {
        return new UnitOfMeasureResource($this->units->setActive($unitOfMeasure, true));
    }

    public function deactivate(UnitOfMeasure $unitOfMeasure): UnitOfMeasureResource
    {
        return new UnitOfMeasureResource($this->units->setActive($unitOfMeasure, false));
    }

    /**
     * Delete a unit nothing references (409 RECORD_IN_USE otherwise).
     */
    public function destroy(UnitOfMeasure $unitOfMeasure): JsonResponse
    {
        $this->units->delete($unitOfMeasure);

        return ApiResponse::success(['deleted' => true]);
    }
}
