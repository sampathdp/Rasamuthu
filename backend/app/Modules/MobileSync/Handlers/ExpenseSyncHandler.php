<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
use App\Modules\Representatives\Models\SalesRepresentative;

/**
 * Submits a representative's expense for office approval (never auto-posted).
 */
class ExpenseSyncHandler implements SyncHandler
{
    public function __construct(private readonly ExpenseService $expenses) {}

    public function type(): string
    {
        return 'expense';
    }

    public function requiredPermission(): string
    {
        return 'expenses.create';
    }

    public function rules(): array
    {
        return [
            'expense_category_code' => ['required', 'string', 'exists:expense_categories,code'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'net_amount' => ['required', 'decimal:0,2', 'gt:0'],
            'payee_name' => ['nullable', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $representative = $context->salesRepresentativeId !== null ? SalesRepresentative::query()->find($context->salesRepresentativeId) : null;
        $branchId = $representative->branch_id ?? $context->user->default_branch_id;

        $expense = $this->expenses->submit([
            'branch_id' => $branchId,
            'expense_category_id' => ExpenseCategory::query()->where('code', $payload['expense_category_code'])->value('id'),
            'expense_date' => $payload['expense_date'],
            'net_amount' => $payload['net_amount'],
            'payee_name' => $payload['payee_name'] ?? null,
            'reference' => $payload['reference'] ?? null,
            'description' => $payload['description'] ?? null,
            'sales_representative_id' => $context->salesRepresentativeId,
            'origin' => 'mobile',
            'client_reference' => $clientTransactionId,
            'mobile_device_id' => $context->device->id,
        ]);

        return new SyncResult('expense', (int) $expense->id, $expense->expense_number, $expense->ulid);
    }
}
