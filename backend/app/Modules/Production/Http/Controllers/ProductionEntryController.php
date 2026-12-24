<?php

namespace App\Modules\Production\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Production\Http\Requests\StoreProductionEntryRequest;
use App\Modules\Production\Http\Resources\ProductionEntryResource;
use App\Modules\Production\Models\ProductionEntry;
use App\Modules\Production\Services\ProductionEntryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Production - Production Entries
 */
class ProductionEntryController extends Controller
{
    private const RELATIONS = ['warehouse', 'items.product', 'items.unit', 'items.prices.priceList'];

    public function __construct(private readonly ProductionEntryService $entries) {}

    /**
     * List production entries. "search" matches the entry number and the batch reference.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['production_date', 'entry_number', 'total_cost', 'created_at'], [
            'status' => ['nullable', Rule::enum(StockDocumentStatus::class)],
            'warehouse_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = ProductionEntry::query()->with(['warehouse'])->withCount('items')
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['warehouse_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('warehouse', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['date_from'] ?? null, fn ($q, string $date) => $q->where('production_date', '>=', $date))
            ->when($validated['date_to'] ?? null, fn ($q, string $date) => $q->where('production_date', '<=', $date));

        ListQuery::search($query, $validated['search'] ?? null, ['entry_number', 'batch_reference']);
        ListQuery::sort($query, $validated['sort'] ?? null, '-production_date');

        return ProductionEntryResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreProductionEntryRequest $request): JsonResponse
    {
        return ApiResponse::success(new ProductionEntryResource($this->entries->createDraft($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(ProductionEntry $productionEntry): ProductionEntryResource
    {
        return new ProductionEntryResource($productionEntry->load(self::RELATIONS));
    }

    public function update(StoreProductionEntryRequest $request, ProductionEntry $productionEntry): ProductionEntryResource
    {
        return new ProductionEntryResource($this->entries->updateDraft($productionEntry, $request->payload())->load(self::RELATIONS));
    }

    public function post(ProductionEntry $productionEntry): ProductionEntryResource
    {
        return new ProductionEntryResource($this->entries->post($productionEntry)->load(self::RELATIONS));
    }

    public function cancel(Request $request, ProductionEntry $productionEntry): ProductionEntryResource
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return new ProductionEntryResource($this->entries->cancelDraft($productionEntry, $validated['reason'])->load(self::RELATIONS));
    }
}
