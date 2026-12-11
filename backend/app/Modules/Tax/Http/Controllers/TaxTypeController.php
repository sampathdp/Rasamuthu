<?php

namespace App\Modules\Tax\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Tax\Http\Requests\StoreTaxTypeRequest;
use App\Modules\Tax\Http\Requests\UpdateTaxTypeRequest;
use App\Modules\Tax\Http\Resources\TaxTypeResource;
use App\Modules\Tax\Models\TaxType;
use App\Modules\Tax\Services\TaxTypeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Tax - Tax Types
 */
class TaxTypeController extends Controller
{
    private const RELATIONS = ['outputAccount', 'inputAccount', 'expenseAccount'];

    public function __construct(private readonly TaxTypeService $types) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'calculation_order'], ['is_active' => ListQuery::BOOLEAN_FILTER]));

        $query = TaxType::query()->with(self::RELATIONS)
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')));
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'calculation_order');

        return TaxTypeResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreTaxTypeRequest $request): JsonResponse
    {
        return ApiResponse::success(new TaxTypeResource($this->types->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(TaxType $taxType): TaxTypeResource
    {
        return new TaxTypeResource($taxType->load(self::RELATIONS));
    }

    /**
     * Update a tax type. Code, applies_to, calculation_order, is_compound and is_recoverable are
     * locked once documents used the type (409 TAX_TYPE_IN_USE).
     */
    public function update(UpdateTaxTypeRequest $request, TaxType $taxType): TaxTypeResource
    {
        return new TaxTypeResource($this->types->update($taxType, $request->payload())->load(self::RELATIONS));
    }

    public function activate(TaxType $taxType): TaxTypeResource
    {
        return new TaxTypeResource($this->types->setActive($taxType, true)->load(self::RELATIONS));
    }

    public function deactivate(TaxType $taxType): TaxTypeResource
    {
        return new TaxTypeResource($this->types->setActive($taxType, false)->load(self::RELATIONS));
    }
}
