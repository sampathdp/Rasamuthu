<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Pricing\Http\Requests\StorePriceListRequest;
use App\Modules\Pricing\Http\Requests\UpdatePriceListRequest;
use App\Modules\Pricing\Http\Resources\PriceListResource;
use App\Modules\Pricing\Services\PriceListService;
use App\Modules\Products\Models\PriceList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Pricing - Price Lists
 */
class PriceListController extends Controller
{
    public function __construct(private readonly PriceListService $priceLists) {}

    /**
     * List price lists. "search" matches code and name.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'created_at'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'is_default' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = PriceList::query()->withCount('prices');
        foreach (['is_active', 'is_default'] as $flag) {
            if (isset($validated[$flag])) {
                $query->where($flag, $request->boolean($flag));
            }
        }
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return PriceListResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StorePriceListRequest $request): JsonResponse
    {
        return ApiResponse::success(new PriceListResource($this->priceLists->create($request->validated())->loadCount('prices')), 201);
    }

    public function show(PriceList $priceList): PriceListResource
    {
        return new PriceListResource($priceList->loadCount('prices'));
    }

    /**
     * Update a price list. The currency and "prices_include_tax" are locked once it holds prices
     * (409 PRICE_LIST_HAS_PRICES).
     */
    public function update(UpdatePriceListRequest $request, PriceList $priceList): PriceListResource
    {
        return new PriceListResource($this->priceLists->update($priceList, $request->validated())->loadCount('prices'));
    }

    /**
     * Make this active list the default list (the previous default stops being the default).
     */
    public function makeDefault(PriceList $priceList): PriceListResource
    {
        return new PriceListResource($this->priceLists->makeDefault($priceList)->loadCount('prices'));
    }

    public function activate(PriceList $priceList): PriceListResource
    {
        return new PriceListResource($this->priceLists->setActive($priceList, true)->loadCount('prices'));
    }

    /**
     * Deactivate a price list. Refused for the default list and for lists still assigned to
     * active customers or customer categories.
     */
    public function deactivate(PriceList $priceList): PriceListResource
    {
        return new PriceListResource($this->priceLists->setActive($priceList, false)->loadCount('prices'));
    }
}
