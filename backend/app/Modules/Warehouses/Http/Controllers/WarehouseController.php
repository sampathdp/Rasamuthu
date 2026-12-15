<?php

namespace App\Modules\Warehouses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Http\Requests\StoreWarehouseRequest;
use App\Modules\Warehouses\Http\Requests\UpdateWarehouseRequest;
use App\Modules\Warehouses\Http\Resources\WarehouseResource;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Services\WarehouseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Master Data - Warehouses
 */
class WarehouseController extends Controller
{
    private const RELATIONS = ['branch', 'salesRepresentative', 'inventoryAccount', 'locations'];

    public function __construct(
        private readonly WarehouseService $warehouses,
        private readonly InventoryVisibility $visibility,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'warehouse_type', 'created_at'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'warehouse_type' => ['nullable', Rule::enum(WarehouseType::class)],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'is_sellable_stock' => ListQuery::BOOLEAN_FILTER,
        ]));

        $allowed = $this->visibility->restrictedMasterWarehouseIds($this->user($request));

        $query = Warehouse::query()->with(self::RELATIONS)
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed ?: [0]))
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when(isset($validated['is_sellable_stock']), fn ($q) => $q->where('is_sellable_stock', $request->boolean('is_sellable_stock')))
            ->when($validated['warehouse_type'] ?? null, fn ($q, string $type) => $q->where('warehouse_type', $type))
            ->when($validated['branch_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('branch', fn ($r) => $r->where('ulid', $ulid)));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return WarehouseResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreWarehouseRequest $request): JsonResponse
    {
        return ApiResponse::success(new WarehouseResource($this->warehouses->create($request->payload())->load(self::RELATIONS)), 201);
    }

    /**
     * Users without "inventory.view_all" only reach their own representative warehouse (others answer 404).
     */
    public function show(Request $request, Warehouse $warehouse): WarehouseResource
    {
        if (! $this->visibility->canSeeWarehouse($this->user($request), (int) $warehouse->id)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        return new WarehouseResource($warehouse->load(self::RELATIONS));
    }

    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse): WarehouseResource
    {
        return new WarehouseResource($this->warehouses->update($warehouse, $request->payload())->load(self::RELATIONS));
    }

    public function activate(Warehouse $warehouse): WarehouseResource
    {
        return new WarehouseResource($this->warehouses->setActive($warehouse, true)->load(self::RELATIONS));
    }

    /**
     * Deactivate a warehouse. Refused with 409 WAREHOUSE_HAS_STOCK while it holds stock.
     */
    public function deactivate(Warehouse $warehouse): WarehouseResource
    {
        return new WarehouseResource($this->warehouses->setActive($warehouse, false)->load(self::RELATIONS));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
