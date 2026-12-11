<?php

namespace App\Modules\Tax\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Products\Models\Product;
use App\Modules\Tax\Http\Requests\TaxCalculationPreviewRequest;
use App\Modules\Tax\Models\TaxCategory;
use App\Modules\Tax\Services\TaxCalculator;
use App\Modules\Tax\Services\TaxConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @tags Tax - Configuration and Calculation
 */
class TaxConfigurationController extends Controller
{
    public function __construct(private readonly TaxConfigurationService $configuration) {}

    /**
     * Approved rates in effect on a date (today by default) for each active tax category, and
     * whether each category is configured.
     */
    public function configuration(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'direction' => ['nullable', Rule::in([TaxCalculator::DIRECTION_SALES, TaxCalculator::DIRECTION_PURCHASES])],
        ]);
        $date = $validated['date'] ?? BusinessClock::todayString();
        $direction = $validated['direction'] ?? TaxCalculator::DIRECTION_SALES;

        return ApiResponse::success($this->configuration->configurationOn($date, $direction), meta: ['date' => $date, 'direction' => $direction]);
    }

    /**
     * Calculation preview with a component-by-component breakdown. A category that requires a
     * rate but has none returns 422 TAX_RATE_NOT_CONFIGURED; no default rate is ever used.
     */
    public function calculate(TaxCalculationPreviewRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $category = isset($validated['tax_category_id'])
            ? TaxCategory::query()->where('ulid', $validated['tax_category_id'])->firstOrFail()
            : Product::query()->where('ulid', $validated['product_id'])->firstOrFail()->taxCategory;

        return ApiResponse::success($this->configuration->preview(
            (string) $validated['amount'],
            $category,
            $validated['date'] ?? BusinessClock::todayString(),
            (bool) ($validated['amount_includes_tax'] ?? false),
            $validated['direction'] ?? TaxCalculator::DIRECTION_SALES,
        ));
    }
}
