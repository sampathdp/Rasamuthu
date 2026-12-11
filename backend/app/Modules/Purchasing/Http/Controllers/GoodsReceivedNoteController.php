<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Purchasing\Http\Requests\StoreGoodsReceivedNoteRequest;
use App\Modules\Purchasing\Http\Resources\GoodsReceivedNoteResource;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Services\GoodsReceivedNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Purchasing - Goods Received Notes
 */
class GoodsReceivedNoteController extends Controller
{
    private const RELATIONS = ['supplier', 'warehouse', 'items.product', 'items.unit'];

    public function __construct(private readonly GoodsReceivedNoteService $notes) {}

    /**
     * List GRNs. "search" matches the GRN number and the supplier delivery reference.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['received_date', 'grn_number', 'total_cost', 'created_at'], [
            'status' => ['nullable', Rule::enum(StockDocumentStatus::class)],
            'supplier_id' => ['nullable', 'string', 'size:26'],
            'warehouse_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = GoodsReceivedNote::query()->with(['supplier', 'warehouse'])->withCount('items')
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['supplier_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('supplier', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['warehouse_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('warehouse', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['date_from'] ?? null, fn ($q, string $date) => $q->where('received_date', '>=', $date))
            ->when($validated['date_to'] ?? null, fn ($q, string $date) => $q->where('received_date', '<=', $date));

        ListQuery::search($query, $validated['search'] ?? null, ['grn_number', 'supplier_delivery_reference']);
        ListQuery::sort($query, $validated['sort'] ?? null, '-received_date');

        return GoodsReceivedNoteResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreGoodsReceivedNoteRequest $request): JsonResponse
    {
        return ApiResponse::success(new GoodsReceivedNoteResource($this->notes->createDraft($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(GoodsReceivedNote $goodsReceivedNote): GoodsReceivedNoteResource
    {
        return new GoodsReceivedNoteResource($goodsReceivedNote->load(self::RELATIONS));
    }

    public function update(StoreGoodsReceivedNoteRequest $request, GoodsReceivedNote $goodsReceivedNote): GoodsReceivedNoteResource
    {
        return new GoodsReceivedNoteResource($this->notes->updateDraft($goodsReceivedNote, $request->payload())->load(self::RELATIONS));
    }

    public function post(GoodsReceivedNote $goodsReceivedNote): GoodsReceivedNoteResource
    {
        return new GoodsReceivedNoteResource($this->notes->post($goodsReceivedNote)->load(self::RELATIONS));
    }

    public function cancel(Request $request, GoodsReceivedNote $goodsReceivedNote): GoodsReceivedNoteResource
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return new GoodsReceivedNoteResource($this->notes->cancelDraft($goodsReceivedNote, $validated['reason'])->load(self::RELATIONS));
    }
}
