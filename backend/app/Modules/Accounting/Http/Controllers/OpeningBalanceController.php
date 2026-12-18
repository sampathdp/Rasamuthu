<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Services\OpeningBalanceService;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Models\Branch;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Accounting - Opening Balances
 */
class OpeningBalanceController extends Controller
{
    public function __construct(private readonly OpeningBalanceService $openingBalances) {}

    /**
     * Load general-ledger opening balances for a branch. Send "validate_only" to check the lines
     * without posting. Anything that does not balance goes to Opening Balance Equity.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'string', 'size:26', 'exists:branches,ulid'],
            'as_of' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'validate_only' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.account_code' => ['required', 'string', 'max:20'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'lines.*.cash_bank_account_id' => ['nullable', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
        ]);

        $lines = array_map(fn (array $l): array => [
            'account_code' => $l['account_code'],
            'debit' => isset($l['debit']) ? (string) $l['debit'] : null,
            'credit' => isset($l['credit']) ? (string) $l['credit'] : null,
            'cash_bank_account_id' => empty($l['cash_bank_account_id']) ? null : (int) CashBankAccount::query()->where('ulid', $l['cash_bank_account_id'])->value('id'),
        ], $validated['lines']);

        $result = $this->openingBalances->import(
            (int) Branch::query()->where('ulid', $validated['branch_id'])->value('id'),
            $validated['as_of'],
            $lines,
            (bool) ($validated['validate_only'] ?? false),
        );

        return ApiResponse::success($result, ($validated['validate_only'] ?? false) ? 200 : 201);
    }
}
