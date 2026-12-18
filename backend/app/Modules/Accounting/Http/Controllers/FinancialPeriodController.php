<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\AccountingPeriod;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\Accounting\Services\AccountingPeriodService;
use App\Modules\Accounting\Services\YearEndClosingService;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Accounting - Financial Periods
 */
class FinancialPeriodController extends Controller
{
    public function __construct(
        private readonly AccountingPeriodService $periods,
        private readonly YearEndClosingService $yearEnd,
    ) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(FinancialYear::query()->with('periods')->orderByDesc('start_date')->get());
    }

    /**
     * Create a financial year with twelve monthly periods.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', 'unique:financial_years,code'],
            'start_date' => ['required', 'date_format:Y-m-d'],
        ]);

        return ApiResponse::success($this->periods->createFinancialYear($validated['code'], $validated['start_date'])->load('periods'), 201);
    }

    public function close(AccountingPeriod $period): JsonResponse
    {
        return ApiResponse::success($this->periods->closePeriod($period));
    }

    public function reopen(Request $request, AccountingPeriod $period): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->periods->reopenPeriod($period, $validated['reason']));
    }

    /** What closing the year would transfer to retained earnings, and what blocks it. */
    public function closingPreview(FinancialYear $year): JsonResponse
    {
        return ApiResponse::success($this->yearEnd->preview($year));
    }

    /** Move the year's profit to retained earnings and close the year and its periods. */
    public function closeYear(FinancialYear $year): JsonResponse
    {
        return ApiResponse::success($this->yearEnd->close($year));
    }

    public function reopenYear(Request $request, FinancialYear $year): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->yearEnd->reopen($year, $validated['reason']));
    }
}
