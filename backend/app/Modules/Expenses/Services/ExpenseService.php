<?php

namespace App\Modules\Expenses\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\Sales\Enums\DocumentStatus;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Expenses from office users or representatives: submitted -> approved -> posted.
 *
 * Posting:  Dr expense category account (total)   Cr paid-from cash/bank account
 *           (or Cr Accounts payable when the expense is owed to a supplier).
 * Recoverable input tax on expenses is not yet split out (see docs/tax/TAX_DESIGN.md).
 */
class ExpenseService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function submit(array $data): Expense
    {
        if (! empty($data['client_reference'])) {
            $existing = Expense::query()->where('client_reference', $data['client_reference'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($data): Expense {
            $category = ExpenseCategory::query()->findOrFail($data['expense_category_id']);
            if (! $category->is_active) {
                throw new BusinessRuleException('EXPENSE_CATEGORY_INACTIVE', "Expense category {$category->code} is inactive.");
            }
            if (($data['origin'] ?? 'web') === 'mobile' && ! $category->is_available_on_mobile) {
                throw new BusinessRuleException('EXPENSE_CATEGORY_NOT_MOBILE', "Expense category {$category->code} cannot be used from mobile devices.");
            }

            $net = Decimal::money($data['net_amount']);
            $tax = Decimal::money($data['tax_amount'] ?? 0);

            $expense = Expense::query()->create([
                'expense_number' => $this->numbers->next('expense', $data['expense_date'], (int) $data['branch_id']),
                'branch_id' => $data['branch_id'],
                'expense_category_id' => $category->id,
                'expense_date' => $data['expense_date'],
                'payee_name' => $data['payee_name'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'net_amount' => (string) $net,
                'tax_amount' => (string) $tax,
                'total_amount' => (string) Decimal::money($net->plus($tax)),
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'paid_from_account_id' => $data['paid_from_account_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'description' => $data['description'] ?? null,
                'sales_representative_id' => $data['sales_representative_id'] ?? null,
                'daily_sales_session_id' => $data['daily_sales_session_id'] ?? null,
                'status' => $category->requires_approval ? DocumentStatus::Submitted : DocumentStatus::Approved,
                'submitted_at' => now(),
                'origin' => $data['origin'] ?? 'web',
                'client_reference' => $data['client_reference'] ?? null,
                'mobile_device_id' => $data['mobile_device_id'] ?? null,
            ]);

            $this->auditLogger->record('expense_submitted', 'expenses', $expense, newValues: [
                'expense_number' => $expense->expense_number, 'total' => (string) $expense->total_amount, 'origin' => $expense->origin,
            ]);

            return $expense;
        });
    }

    public function approve(Expense $expense): Expense
    {
        // Maker-checker (BD-26): whoever recorded an expense cannot approve it.
        if ($expense->created_by !== null && (int) $expense->created_by === (int) Auth::id()) {
            throw new BusinessRuleException('EXPENSE_SELF_APPROVAL', 'An expense must be approved by someone other than the person who recorded it.', status: 403);
        }

        return $this->transition($expense, DocumentStatus::Submitted, DocumentStatus::Approved, 'expense_approved', [
            'approved_at' => now(), 'approved_by' => Auth::id(),
        ]);
    }

    public function reject(Expense $expense, string $reason): Expense
    {
        return $this->transition($expense, DocumentStatus::Submitted, DocumentStatus::Rejected, 'expense_rejected', [
            'rejection_reason' => mb_substr($reason, 0, 500),
        ]);
    }

    public function post(Expense $expense): Expense
    {
        return DB::transaction(function () use ($expense): Expense {
            /** @var Expense $locked */
            $locked = Expense::query()->with('category')->lockForUpdate()->findOrFail($expense->id);
            if ($locked->status !== DocumentStatus::Approved) {
                throw new BusinessRuleException('EXPENSE_NOT_APPROVED', "Expense {$locked->expense_number} must be approved before posting.", status: 409);
            }

            $narration = "Expense {$locked->expense_number}".($locked->payee_name ? " - {$locked->payee_name}" : '');
            $dims = array_filter([
                'sales_representative_id' => $locked->sales_representative_id,
                'supplier_id' => $locked->supplier_id,
            ]);

            if ($locked->paid_from_account_id !== null) {
                $paidFrom = CashBankAccount::query()->findOrFail($locked->paid_from_account_id);
                $creditAccountId = (int) $paidFrom->gl_account_id;
                $dims['cash_bank_account_id'] = (int) $paidFrom->id;
            } elseif ($locked->supplier_id !== null) {
                $creditAccountId = $this->accounts->idFor(AccountMappingKey::AccountsPayable);
            } else {
                throw new BusinessRuleException('EXPENSE_PAYMENT_SOURCE_REQUIRED', 'Specify the paying cash/bank account or the supplier owed.');
            }

            $journal = $this->journals->post(new JournalEntryData(
                branchId: (int) $locked->branch_id,
                entryDate: $locked->expense_date->toDateString(),
                source: JournalSource::Expense,
                narration: $narration,
                lines: [
                    JournalLineData::debit((int) $locked->category->account_id, $locked->total_amount, $narration, $dims),
                    JournalLineData::credit($creditAccountId, $locked->total_amount, $narration, $dims),
                ],
                sourceType: Expense::SOURCE_TYPE,
                sourceId: (int) $locked->id,
                sourceEvent: 'posting',
                sourceReference: $locked->expense_number,
            ));

            $locked->forceFill(['status' => DocumentStatus::Posted, 'posted_at' => now(), 'posted_by' => Auth::id()])->save();
            $this->auditLogger->record('expense_posted', 'expenses', $locked, newValues: ['journal_entry' => $journal->entry_number]);

            return $locked;
        });
    }

    /** Reverses a posted expense: the ledger gets the mirror entry and the expense becomes reversed. */
    public function reverse(Expense $expense, string $reason): Expense
    {
        return DB::transaction(function () use ($expense, $reason): Expense {
            /** @var Expense $locked */
            $locked = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($locked->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('INVALID_EXPENSE_STATUS', "Expense {$locked->expense_number} is {$locked->status->value}; only a posted expense can be reversed.", status: 409);
            }
            $original = $this->journals->findBySource(Expense::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this expense was not found.');
            $this->journals->reverse($original, "Expense {$locked->expense_number} reversed: {$reason}");
            $locked->forceFill(['status' => DocumentStatus::Reversed, 'reversed_at' => now(), 'reversed_by' => Auth::id(), 'reversal_reason' => mb_substr($reason, 0, 500)])->save();
            $this->auditLogger->record('expense_reversed', 'expenses', $locked, newValues: ['reason' => $reason]);

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function transition(Expense $expense, DocumentStatus $from, DocumentStatus $to, string $event, array $changes): Expense
    {
        return DB::transaction(function () use ($expense, $from, $to, $event, $changes): Expense {
            /** @var Expense $locked */
            $locked = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($locked->status !== $from) {
                throw new BusinessRuleException('INVALID_EXPENSE_STATUS', "Expense {$locked->expense_number} is {$locked->status->value}.", status: 409);
            }

            $locked->forceFill(['status' => $to] + $changes)->save();
            $this->auditLogger->record($event, 'expenses', $locked, ['status' => $from->value], ['status' => $to->value]);

            return $locked;
        });
    }
}
