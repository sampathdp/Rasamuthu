<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Http\Requests\StoreLoadingSheetRequest;
use App\Modules\Inventory\Http\Resources\LoadingSheetResource;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Inventory\Services\LoadingSheetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Inventory - Loading Sheets
 */
class LoadingSheetController extends Controller
{
    private const RELATIONS = ['items.product', 'items.unit', 'sourceWarehouse', 'destinationWarehouse', 'vehicle', 'salesRepresentative', 'postedByUser', 'receivedByUser'];

    public function __construct(
        private readonly LoadingSheetService $sheets,
        private readonly InventoryVisibility $visibility,
    ) {}

    /**
     * List loading sheets (loads, returns and damage hand-overs). Users without
     * "inventory.view_all" only see sheets of their own vehicle.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        PublicIdInput::toInternalIds($request, ['vehicle_id' => 'vehicles', 'sales_representative_id' => 'sales_representatives']);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'in:load,return,damage'],
            'vehicle_id' => ['nullable', 'integer'],
            'sales_representative_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:draft,posted,cancelled,reversed'],
            'confirmation_status' => ['nullable', 'in:pending,confirmed'],
            'search' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->scoped($request, StockTransfer::query()->whereNotNull('loading_sheet_number'))
            ->with(['sourceWarehouse', 'destinationWarehouse', 'vehicle', 'salesRepresentative', 'postedByUser', 'receivedByUser']);

        $type = isset($validated['type']) ? LoadingSheetService::TYPES[$validated['type']]['transfer_type'] : null;

        $sheets = $query
            ->when($type, fn ($q, string $t) => $q->where('transfer_type', $t))
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('transfer_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('transfer_date', '<=', $d))
            ->when($validated['vehicle_id'] ?? null, fn ($q, $id) => $q->where('vehicle_id', $id))
            ->when($validated['sales_representative_id'] ?? null, fn ($q, $id) => $q->where('sales_representative_id', $id))
            ->when($validated['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($validated['confirmation_status'] ?? null, fn ($q, $s) => $q->where('confirmation_status', $s))
            ->when($validated['search'] ?? null, fn ($q, $s) => $q->where('loading_sheet_number', 'like', "{$s}%"))
            ->orderByDesc('transfer_date')->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25);

        return LoadingSheetResource::collection($sheets);
    }

    public function store(StoreLoadingSheetRequest $request): JsonResponse
    {
        $sheet = $this->sheets->create($request->validated());

        return ApiResponse::success(new LoadingSheetResource($sheet->load(self::RELATIONS)), 201);
    }

    public function show(Request $request, StockTransfer $stockTransfer): LoadingSheetResource
    {
        $this->ensureVisible($request, $stockTransfer);

        return new LoadingSheetResource($stockTransfer->load(self::RELATIONS));
    }

    /**
     * Issue a draft sheet: moves the stock.
     */
    public function issue(Request $request, StockTransfer $stockTransfer): LoadingSheetResource
    {
        $this->ensureVisible($request, $stockTransfer);

        return new LoadingSheetResource($this->sheets->issue($stockTransfer)->load(self::RELATIONS));
    }

    /**
     * The representative confirms receipt of an issued load. Stock is not changed.
     */
    public function confirm(Request $request, StockTransfer $stockTransfer): LoadingSheetResource
    {
        return new LoadingSheetResource($this->sheets->confirm($stockTransfer, $this->user($request))->load(self::RELATIONS));
    }

    /**
     * @template TBuilder of \Illuminate\Contracts\Database\Eloquent\Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    private function scoped(Request $request, $query)
    {
        $ids = $this->visibility->restrictedWarehouseIds($this->user($request));
        if ($ids !== null) {
            $query->where(fn ($q) => $q->whereIn('source_warehouse_id', $ids ?: [0])->orWhereIn('destination_warehouse_id', $ids ?: [0]));
        }

        return $query;
    }

    /**
     * Sheets outside the user's scope answer 404 so other vehicles' sheet ids cannot be probed.
     */
    private function ensureVisible(Request $request, StockTransfer $sheet): void
    {
        $user = $this->user($request);
        $visible = $sheet->loading_sheet_number !== null
            && ($this->visibility->canSeeWarehouse($user, (int) $sheet->source_warehouse_id) || $this->visibility->canSeeWarehouse($user, (int) $sheet->destination_warehouse_id));
        if (! $visible) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
