<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Reports\BalanceSheetReport;
use App\Modules\Accounting\Reports\CashBankBookReport;
use App\Modules\Accounting\Reports\GeneralLedgerReport;
use App\Modules\Accounting\Reports\ProfitAndLossReport;
use App\Modules\Accounting\Reports\TrialBalanceReport;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Financial statements generated exclusively from posted journal lines.
 *
 * @tags Accounting - Financial Reports
 */
class FinancialReportController extends Controller
{
    public function trialBalance(Request $request, TrialBalanceReport $report): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'include_zero_balances' => ['nullable', 'boolean'],
        ]);

        return ApiResponse::success($report->generate(
            $validated['date_to'],
            $validated['date_from'] ?? null,
            $validated['branch_id'] ?? null,
            (bool) ($validated['include_zero_balances'] ?? false),
        ));
    }

    public function generalLedger(Request $request, GeneralLedgerReport $report): JsonResponse
    {
        $validated = $request->validate([
            'account_code' => ['required', 'string', 'exists:accounts,code'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $account = Account::query()->where('code', $validated['account_code'])->firstOrFail();

        return ApiResponse::success($report->generate(
            $account,
            $validated['date_from'],
            $validated['date_to'],
            $validated['branch_id'] ?? null,
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 100),
        ));
    }

    public function profitAndLoss(Request $request, ProfitAndLossReport $report): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        return ApiResponse::success($report->generate($validated['date_from'], $validated['date_to'], $validated['branch_id'] ?? null));
    }

    public function balanceSheet(Request $request, BalanceSheetReport $report): JsonResponse
    {
        $validated = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        return ApiResponse::success($report->generate($validated['as_of'], $validated['branch_id'] ?? null));
    }

    /** Cash book or bank book: receipts and payments of one cash or bank account with a running balance. */
    public function cashBook(Request $request, CashBankBookReport $report): JsonResponse
    {
        $validated = $request->validate([
            'cash_bank_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $account = CashBankAccount::query()->where('ulid', $validated['cash_bank_account_id'])->firstOrFail();

        return ApiResponse::success($report->book($account, $validated['date_from'], $validated['date_to'], (int) ($validated['page'] ?? 1), (int) ($validated['per_page'] ?? 100)));
    }

    /** One day's opening, receipts, payments and closing for every cash and bank account. */
    public function dailyCashSummary(Request $request, CashBankBookReport $report): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        return ApiResponse::success($report->dailySummary($validated['date'], $validated['branch_id'] ?? null));
    }
}
