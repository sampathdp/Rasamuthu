<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Inventory\Http\Resources\StockAdjustmentResource;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Services\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Inventory - Stock Adjustments
 */
class StockAdjustmentController extends Controller
{
    public function __construct(private readonly StockAdjustmentService $adjustments) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'stock_adjustment_reason_id' => ['required', 'integer', 'exists:stock_adjustment_reasons,id'],
            'adjustment_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'integer', 'exists:units_of_measure,id'],
            'items.*.direction' => ['required', 'in:in,out'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            /** Cost per entered unit; required for meaningful valuation of increases. */
            'items.*.unit_cost' => ['nullable', 'decimal:0,6', 'min:0'],
            'items.*.location_id' => ['nullable', 'integer', 'exists:warehouse_locations,id'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:inventory_batches,id'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        return ApiResponse::success(new StockAdjustmentResource($this->adjustments->createDraft($validated)->load(['items.product', 'reason', 'warehouse'])), 201);
    }

    public function show(StockAdjustment $stockAdjustment): JsonResponse
    {
        return ApiResponse::success(new StockAdjustmentResource($stockAdjustment->load(['items.product', 'reason', 'warehouse'])));
    }

    public function post(StockAdjustment $stockAdjustment): JsonResponse
    {
        return ApiResponse::success(new StockAdjustmentResource($this->adjustments->post($stockAdjustment)->load(['items.product', 'reason', 'warehouse'])));
    }
}
