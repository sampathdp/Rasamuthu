<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Collections\Services\ReceiptVisibility;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Core\Support\CostVisibility;
use App\Modules\Expenses\Services\ExpenseVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Reports\DailySalesDetailReport;
use App\Modules\Reporting\Reports\DailySummaryReport;
use App\Modules\Reporting\Reports\ItemSalesReport;
use App\Modules\Reporting\Reports\PeriodSummaryReport;
use App\Modules\Reporting\Reports\ReceivablesAgingReport;
use App\Modules\Reporting\Reports\SalesSummaryReport;
use App\Modules\Sales\Services\InvoiceVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Reports
 */
class ReportController extends Controller
{
    public function __construct(private readonly InvoiceVisibility $visibility) {}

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

        $validated['branch_id'] = BranchAccess::lockedBranchId() ?? $validated['branch_id'] ?? null;

        $ownId = $this->ownRepresentativeId($request);
        if ($ownId !== null) {
            $validated['sales_representative_id'] = $ownId;
        }

        return ApiResponse::success($report->generate($validated, CostVisibility::allows($request)));
    }

    public function itemSales(Request $request, ItemSalesReport $report): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sales_representative_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $validated['branch_id'] = BranchAccess::lockedBranchId() ?? $validated['branch_id'] ?? null;

        $ownId = $this->ownRepresentativeId($request);
        if ($ownId !== null) {
            $validated['sales_representative_id'] = $ownId;
        }

        return ApiResponse::success($report->generate($validated));
    }

    public function dailySummary(Request $request, DailySummaryReport $report, ReceiptVisibility $receipts): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $branchId = BranchAccess::lockedBranchId() ?? $validated['branch_id'] ?? null;

        return ApiResponse::success($report->generate(
            $validated['date'],
            $branchId === null ? null : (int) $branchId,
            $this->ownRepresentativeId($request),
            $receipts->restrictedRepresentativeId($request->user()),
        ));
    }

    /**
     * The full sales report of one day. Collections need "collections.receipts.view", the invoice
     * list "sales.invoices.view" and expenses "expenses.view"; without them that part is null.
     */
    public function dailyDetail(Request $request, DailySalesDetailReport $report, ReceiptVisibility $receipts, ExpenseVisibility $expenses): JsonResponse
    {
        PublicIdInput::toInternalIds($request, ['branch_id' => 'branches', 'sales_representative_id' => 'sales_representatives']);
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
            'sales_representative_id' => ['nullable', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $branchId = BranchAccess::lockedBranchId() ?? $validated['branch_id'] ?? null;
        $chosen = isset($validated['sales_representative_id']) ? (int) $validated['sales_representative_id'] : null;

        return ApiResponse::success($report->generate(
            $validated['date'],
            $branchId === null ? null : (int) $branchId,
            [
                'invoices' => $this->ownRepresentativeId($request) ?? $chosen,
                'receipts' => $receipts->restrictedRepresentativeId($user) ?? $chosen,
                'expenses' => $expenses->restrictedRepresentativeId($user) ?? $chosen,
            ],
            [
                'invoices' => $user->hasPermission('sales.invoices.view'),
                'receipts' => $user->hasPermission('collections.receipts.view'),
                'expenses' => $user->hasPermission('expenses.view'),
                'costs' => CostVisibility::allows($request),
            ],
        ));
    }

    public function periodSummary(Request $request, PeriodSummaryReport $report, ReceiptVisibility $receipts): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'group_by' => ['required', 'in:day,month'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $branchId = BranchAccess::lockedBranchId() ?? $validated['branch_id'] ?? null;

        return ApiResponse::success($report->generate(
            $validated['date_from'],
            $validated['date_to'],
            $validated['group_by'],
            $branchId === null ? null : (int) $branchId,
            $this->ownRepresentativeId($request),
            $receipts->restrictedRepresentativeId($request->user()),
        ));
    }

    public function receivablesAging(Request $request, ReceivablesAgingReport $report): JsonResponse
    {
        $validated = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'sales_representative_id' => ['nullable', 'integer'],
        ]);

        $repId = $this->ownRepresentativeId($request) ?? $validated['sales_representative_id'] ?? null;

        return ApiResponse::success($report->generate($validated['as_of'], $repId === null ? null : (int) $repId));
    }

    /**
     * A sales representative without "sales.invoices.view_all" only reports on their own sales,
     * whatever filter they send. Null when no such limit applies; zero (no linked
     * representative) matches nothing.
     */
    private function ownRepresentativeId(Request $request): ?int
    {
        return $this->visibility->restrictedRepresentativeId($request->user());
    }
}
