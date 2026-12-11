<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Pricing\Http\Requests\StoreProductPriceRequest;
use App\Modules\Pricing\Http\Requests\UpdateProductPriceRequest;
use App\Modules\Pricing\Http\Resources\ProductPriceResource;
use App\Modules\Pricing\Services\ProductPriceService;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Pricing - Product Prices
 */
class ProductPriceController extends Controller
{
    private const RELATIONS = ['priceList', 'product', 'unit'];

    public function __construct(private readonly ProductPriceService $prices) {}

    /**
     * List price records. "search" matches the product code and name; "effective_on" keeps the
     * records whose period contains that date.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['effective_from', 'price', 'created_at'], [
            'price_list_id' => ['nullable', 'string', 'size:26'],
            'product_id' => ['nullable', 'string', 'size:26'],
            'unit_id' => ['nullable', 'string', 'size:26'],
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'effective_on' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = ProductPrice::query()->with(self::RELATIONS)
            ->when($validated['price_list_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('priceList', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['product_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('product', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['unit_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('unit', fn ($r) => $r->where('ulid', $ulid)))
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($validated['effective_on'] ?? null, fn ($q, string $date) => $q->where('effective_from', '<=', $date)
                ->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $date)));

        $term = trim((string) ($validated['search'] ?? ''));
        if ($term !== '') {
            $query->whereHas('product', fn ($product) => ListQuery::search($product, $term, ['code', 'name']));
        }
        ListQuery::sort($query, $validated['sort'] ?? null, '-effective_from');

        return ProductPriceResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    /**
     * Create a price version. Overlapping active periods are rejected (409 PRICE_PERIOD_OVERLAP)
     * unless "supersede" is true, which ends the current price the day before.
     */
    public function store(StoreProductPriceRequest $request): JsonResponse
    {
        return ApiResponse::success(new ProductPriceResource($this->prices->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(ProductPrice $productPrice): ProductPriceResource
    {
        return new ProductPriceResource($productPrice->load(self::RELATIONS));
    }

    /**
     * Correct a price. Once it has been charged on an invoice only the end date (not before the
     * last use) and notes can change (409 PRICE_IN_USE).
     */
    public function update(UpdateProductPriceRequest $request, ProductPrice $productPrice): ProductPriceResource
    {
        return new ProductPriceResource($this->prices->update($productPrice, $request->validated())->load(self::RELATIONS));
    }

    public function activate(ProductPrice $productPrice): ProductPriceResource
    {
        return new ProductPriceResource($this->prices->setActive($productPrice, true)->load(self::RELATIONS));
    }

    public function deactivate(ProductPrice $productPrice): ProductPriceResource
    {
        return new ProductPriceResource($this->prices->setActive($productPrice, false)->load(self::RELATIONS));
    }

    /**
     * Full price history of a product: every record on every list, active or not, newest first.
     */
    public function history(Request $request, Product $product): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'price_list_id' => ['nullable', 'string', 'size:26'],
            'unit_id' => ['nullable', 'string', 'size:26'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.ListQuery::MAX_PER_PAGE],
        ]);

        $query = ProductPrice::query()->with(self::RELATIONS)->where('product_id', $product->id)
            ->when($validated['price_list_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('priceList', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['unit_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('unit', fn ($r) => $r->where('ulid', $ulid)))
            ->orderBy('price_list_id')->orderBy('unit_id')->orderByDesc('effective_from')->orderByDesc('id');

        return ProductPriceResource::collection($query->paginate(ListQuery::perPage($validated)));
    }
}
