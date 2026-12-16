<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Core\Support\CostVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Inventory\Services\StockDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @tags Inventory
 */
class InventoryController extends Controller
{
    public function __construct(private readonly InventoryVisibility $visibility) {}

    /**
     * Current stock per product and warehouse. Weighted-average valuation (average_unit_cost,
     * total_value) is included only for users with "inventory.costs.view". Users without
     * "inventory.view_all" only see the stock of their own stock.
     */
    public function balances(Request $request): JsonResponse
    {
        PublicIdInput::toInternalIds($request, ['warehouse_id' => 'warehouses', 'product_id' => 'products']);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'only_in_stock' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $allowed = $this->visibility->restrictedWarehouseIds($this->user($request));

        $page = DB::table('inventory_valuations as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('warehouses as w', 'w.id', '=', 'v.warehouse_id')
            ->join('units_of_measure as u', 'u.id', '=', 'p.base_unit_id')
            ->when($allowed !== null, fn ($q) => $q->whereIn('v.warehouse_id', $allowed ?: [0]))
            ->when(BranchAccess::lockedBranchId(), fn ($q, int $id) => $q->where('w.branch_id', $id))
            ->when($validated['warehouse_id'] ?? null, fn ($q, $id) => $q->where('v.warehouse_id', $id))
            ->when($validated['product_id'] ?? null, fn ($q, $id) => $q->where('v.product_id', $id))
            ->when((bool) ($validated['only_in_stock'] ?? false), fn ($q) => $q->where('v.quantity', '<>', 0))
            ->orderBy('p.code')->orderBy('w.code')
            ->select(['p.ulid as product_id', 'p.code as product_code', 'p.name as product_name', 'w.ulid as warehouse_id', 'w.code as warehouse_code', 'w.name as warehouse_name',
                'u.code as unit', 'v.quantity', ...(CostVisibility::allows($request) ? ['v.average_unit_cost', 'v.total_value'] : []), 'v.updated_at'])
            ->paginate($validated['per_page'] ?? 50);

        return ApiResponse::success($page->items(), meta: [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    /**
     * Stock movement ledger (stock card) with filters.
     */
    public function movements(Request $request): JsonResponse
    {
        PublicIdInput::toInternalIds($request, ['warehouse_id' => 'warehouses', 'product_id' => 'products']);
        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'movement_type' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $allowed = $this->visibility->restrictedWarehouseIds($this->user($request));

        $page = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('warehouses as cw', 'cw.id', '=', 'm.counterpart_warehouse_id')
            ->when($validated['product_id'] ?? null, fn ($q, $id) => $q->where('m.product_id', $id))
            ->when($allowed !== null, fn ($q) => $q->whereIn('m.warehouse_id', $allowed ?: [0]))
            ->when(BranchAccess::lockedBranchId(), fn ($q, int $id) => $q->where('w.branch_id', $id))
            ->when($validated['warehouse_id'] ?? null, fn ($q, $id) => $q->where('m.warehouse_id', $id))
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('m.movement_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('m.movement_date', '<=', $d))
            ->when($validated['movement_type'] ?? null, fn ($q, $t) => $q->where('m.movement_type', $t))
            ->orderByDesc('m.movement_date')->orderByDesc('m.id')
            ->select(['m.ulid as id', 'm.movement_date', 'm.movement_type', 'p.ulid as product_id', 'p.code as product_code', 'p.name as product_name', 'w.ulid as warehouse_id', 'w.code as warehouse_code',
                ...($allowed === null ? ['cw.ulid as counterpart_warehouse_id', 'cw.code as counterpart_warehouse_code', 'cw.name as counterpart_warehouse_name'] : []),
                'm.quantity', ...(CostVisibility::allows($request) ? ['m.unit_cost', 'm.total_cost'] : []), 'm.bucket_quantity_after', 'm.valuation_quantity_after',
                'm.source_type', 'm.source_reference', 'm.created_at'])
            ->paginate($validated['per_page'] ?? 50);

        return ApiResponse::success($page->items(), meta: [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    /**
     * Management stock dashboard: main warehouse stock, stock per representative,
     * loaded/returned/damaged/sold quantities for the period (default today) and remaining representative
     * stock. Requires "inventory.view_all".
     */
    public function dashboard(Request $request, StockDashboardService $dashboard): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        $today = BusinessClock::today()->toDateString();

        return ApiResponse::success($dashboard->build($validated['date_from'] ?? $today, $validated['date_to'] ?? $validated['date_from'] ?? $today, CostVisibility::allows($request)));
    }

    /**
     * Verify balances and valuations against the movement ledger.
     */
    public function reconcile(InventoryReconciliationService $service): JsonResponse
    {
        return ApiResponse::success($service->reconcile());
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
