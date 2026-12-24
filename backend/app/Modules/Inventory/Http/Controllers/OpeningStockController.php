<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Services\SpreadsheetImporter;
use App\Modules\Inventory\Http\Resources\StockAdjustmentResource;
use App\Modules\Inventory\Services\OpeningStockImportService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Inventory - Opening Stock
 */
class OpeningStockController extends Controller
{
    /**
     * Imports and posts the opening stock of one store. Any invalid row answers IMPORT_FAILED
     * with the errors per row and nothing is written.
     */
    public function import(Request $request, OpeningStockImportService $import): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'string', 'exists:warehouses,ulid'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'rows' => ['required', 'array', 'list', 'min:1', 'max:'.SpreadsheetImporter::MAX_ROWS],
            'rows.*' => ['array'],
        ]);
        $warehouse = Warehouse::query()->where('ulid', $validated['warehouse_id'])->firstOrFail();

        $adjustment = $import->import($warehouse, $validated['date'], $validated['rows'], $validated['notes'] ?? null, (bool) $request->user()?->can('pricing.manage'));

        return ApiResponse::success(new StockAdjustmentResource($adjustment->load(['items.product', 'reason', 'warehouse'])), 201);
    }
}
