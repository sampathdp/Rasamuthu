<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Reporting\Reports\ReceivablesAgingReport;
use App\Modules\Reporting\Reports\SalesSummaryReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Reports
 */
class ReportController extends Controller
{
    public function salesSummary(Request $request, SalesSummaryReport $report): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'group_by' => ['required', 'in:sales_representative,customer,route,origin,day'],
            'sales_representative_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        return ApiResponse::success($report->generate($validated));
    }

    public function receivablesAging(Request $request, ReceivablesAgingReport $report): JsonResponse
    {
        $validated = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'sales_representative_id' => ['nullable', 'integer'],
        ]);

        return ApiResponse::success($report->generate($validated['as_of'], $validated['sales_representative_id'] ?? null));
    }
}
