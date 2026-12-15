<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Inventory\Http\Resources\StockTransferResource;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Inventory\Services\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Inventory - Stock Transfers
 */
class StockTransferController extends Controller
{
    public function __construct(
        private readonly StockTransferService $transfers,
        private readonly InventoryVisibility $visibility,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'source_warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'destination_warehouse_id' => ['required', 'integer', 'exists:warehouses,id', 'different:source_warehouse_id'],
            'transfer_date' => ['required', 'date_format:Y-m-d'],
            'transfer_type' => ['nullable', 'in:standard,representative_load,representative_unload,representative_damage'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'integer', 'exists:units_of_measure,id'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:inventory_batches,id'],
        ]);

        return ApiResponse::success(new StockTransferResource($this->transfers->createDraft($validated)->load(['items.product', 'sourceWarehouse', 'destinationWarehouse'])), 201);
    }

    public function show(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        $user = $request->user();
        if (! $this->visibility->canSeeWarehouse($user, (int) $stockTransfer->source_warehouse_id) && ! $this->visibility->canSeeWarehouse($user, (int) $stockTransfer->destination_warehouse_id)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        return ApiResponse::success(new StockTransferResource($stockTransfer->load(['items.product', 'sourceWarehouse', 'destinationWarehouse'])));
    }

    public function post(StockTransfer $stockTransfer): JsonResponse
    {
        return ApiResponse::success(new StockTransferResource($this->transfers->post($stockTransfer)->load(['items.product', 'sourceWarehouse', 'destinationWarehouse'])));
    }
}
