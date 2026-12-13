<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Expenses\Services\ExpenseVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Expenses
 */
class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenses,
        private readonly ExpenseVisibility $visibility,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'expense_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'net_amount' => ['required', 'decimal:0,2', 'gt:0'],
            'tax_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'payee_name' => ['nullable', 'string', 'max:150'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'paid_from_account_id' => ['nullable', 'integer', 'exists:cash_bank_accounts,id'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($user);
        if ($ownRepresentativeId !== null && $ownRepresentativeId !== 0) {
            // A representative records expenses only under their own name.
            if (isset($validated['sales_representative_id']) && (int) $validated['sales_representative_id'] !== $ownRepresentativeId) {
                throw new BusinessRuleException('FORBIDDEN', 'You can only record expenses for your own sales representative.', status: 403);
            }
            $validated['sales_representative_id'] = $ownRepresentativeId;
        }

        return ApiResponse::success($this->present($this->expenses->submit($validated + ['origin' => 'web'])), 201);
    }

    public function show(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);

        return ApiResponse::success($this->present($expense));
    }

    public function approve(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);

        return ApiResponse::success($this->present($this->expenses->approve($expense)));
    }

    public function reject(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->expenses->reject($expense, $validated['reason'])));
    }

    public function post(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);

        return ApiResponse::success($this->present($this->expenses->post($expense)));
    }

    /**
     * Out-of-scope expenses answer 404 so another representative's expense ids cannot be probed.
     */
    private function ensureVisible(Request $request, Expense $expense): void
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->visibility->canSee($user, $expense)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Expense $expense): array
    {
        return [
            'id' => $expense->ulid,
            'expense_number' => $expense->expense_number,
            'expense_date' => $expense->expense_date->toDateString(),
            'status' => $expense->status->value,
            'origin' => $expense->origin,
            'payee_name' => $expense->payee_name,
            'net_amount' => (string) $expense->net_amount,
            'tax_amount' => (string) $expense->tax_amount,
            'total_amount' => (string) $expense->total_amount,
            'description' => $expense->description,
            'rejection_reason' => $expense->rejection_reason,
        ];
    }
}
