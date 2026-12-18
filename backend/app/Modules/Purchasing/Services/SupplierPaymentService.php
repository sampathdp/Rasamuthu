<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Banking\Models\Cheque;
use App\Modules\Banking\Services\ChequeRegistrar;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Suppliers\Models\Supplier;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Supplier payments and accounts-payable allocation.
 *
 *  - Posting:     Dr Accounts payable   Cr cash/bank account   (+ supplier ledger debit)
 *  - Allocation:  links payment money to invoices (partial, many invoices per payment, many
 *                 payments per invoice). Rows are locked in id order, so concurrent
 *                 allocations can never over-allocate.
 *  - Reversal:    reverses the journal, voids allocations and restores invoice balances.
 * Unallocated money remains a debit on the supplier's account (advance).
 */
class SupplierPaymentService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly SupplierLedgerService $supplierLedger,
        private readonly ChequeRegistrar $cheques,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{supplier_id: int, payment_date: string, payment_method_id: int, cash_bank_account_id: int, amount: string, reference?: string|null, notes?: string|null}  $data
     */
    public function create(array $data): SupplierPayment
    {
        return DB::transaction(function () use ($data): SupplierPayment {
            $supplier = Supplier::query()->findOrFail($data['supplier_id']);
            if ($supplier->status !== 'active') {
                throw new BusinessRuleException('SUPPLIER_NOT_ACTIVE', "Supplier {$supplier->code} is not active.");
            }
            $account = CashBankAccount::query()->findOrFail($data['cash_bank_account_id']);
            if (! $account->is_active) {
                throw new BusinessRuleException('CASH_ACCOUNT_INACTIVE', "Account {$account->code} is inactive.");
            }
            if ($account->sales_representative_id !== null) {
                throw new BusinessRuleException('CASH_ACCOUNT_IS_FLOAT', 'Suppliers cannot be paid from a sales representative\'s cash float.');
            }

            $amount = Decimal::money($data['amount']);
            if (! $amount->isPositive()) {
                throw new BusinessRuleException('PAYMENT_AMOUNT_INVALID', 'The payment amount must be greater than zero.');
            }

            $payment = SupplierPayment::query()->create([
                'payment_number' => $this->numbers->next('supplier_payment', $data['payment_date'], (int) $account->branch_id),
                'branch_id' => $account->branch_id,
                'supplier_id' => $supplier->id,
                'payment_date' => $data['payment_date'],
                'payment_method_id' => $data['payment_method_id'],
                'cash_bank_account_id' => $account->id,
                'amount' => (string) $amount,
                'allocated_amount' => '0',
                'unallocated_amount' => (string) $amount,
                'reference' => $data['reference'] ?? null,
                'status' => DocumentStatus::Draft,
                'notes' => $data['notes'] ?? null,
            ]);

            if (PaymentMethod::query()->whereKey($data['payment_method_id'])->value('method_type') === 'cheque') {
                if ($account->account_kind !== 'bank') {
                    throw new BusinessRuleException('CHEQUE_NEEDS_BANK_ACCOUNT', 'Cheques are written from a bank account, not a cash account.');
                }
                $cheque = $this->cheques->issued((int) $supplier->id, (string) ($data['reference'] ?? ''), (string) $amount, $data['cheque_date'] ?? $data['payment_date'], $data['payment_date'], $account);
                $payment->forceFill(['cheque_id' => $cheque->id])->save();
            }

            $this->auditLogger->record('supplier_payment_created', 'purchasing', $payment, newValues: [
                'number' => $payment->payment_number, 'amount' => (string) $amount,
            ]);

            return $payment;
        });
    }

    public function post(SupplierPayment $payment): SupplierPayment
    {
        return DB::transaction(function () use ($payment): SupplierPayment {
            /** @var SupplierPayment $locked */
            $locked = SupplierPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->status !== DocumentStatus::Draft) {
                throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "Payment {$locked->payment_number} is already {$locked->status->value}.", status: 409);
            }

            $account = CashBankAccount::query()->findOrFail($locked->cash_bank_account_id);
            if (! $account->is_active) {
                throw new BusinessRuleException('CASH_ACCOUNT_INACTIVE', "Account {$account->code} is inactive.");
            }

            $dims = ['supplier_id' => (int) $locked->supplier_id];
            $narration = "Supplier payment {$locked->payment_number}";

            $journal = $this->journals->post(new JournalEntryData(
                branchId: (int) $locked->branch_id,
                entryDate: $locked->payment_date->toDateString(),
                source: JournalSource::SupplierPayment,
                narration: $narration,
                lines: [
                    JournalLineData::debit($this->accounts->idFor(AccountMappingKey::AccountsPayable), $locked->amount, $narration, $dims),
                    JournalLineData::credit((int) $account->gl_account_id, $locked->amount, $narration, $dims + ['cash_bank_account_id' => (int) $account->id]),
                ],
                sourceType: SupplierPayment::SOURCE_TYPE,
                sourceId: (int) $locked->id,
                sourceEvent: 'posting',
                sourceReference: $locked->payment_number,
            ));

            $this->supplierLedger->record(
                (int) $locked->supplier_id, $locked->payment_date->toDateString(), SupplierPayment::SOURCE_TYPE,
                (int) $locked->id, $locked->payment_number, Decimal::of($locked->amount), BigDecimal::zero(), (int) $journal->id, $narration,
            );

            $locked->forceFill(['status' => DocumentStatus::Posted, 'posted_at' => now(), 'posted_by' => Auth::id()])->save();
            $this->auditLogger->record('supplier_payment_posted', 'purchasing', $locked, newValues: [
                'number' => $locked->payment_number, 'journal_entry' => $journal->entry_number,
            ]);

            return $locked;
        });
    }

    /**
     * Allocates a posted payment to invoices of the same supplier.
     *
     * @param  array<int, string>  $allocations  purchase_invoice_id => amount
     */
    public function allocate(SupplierPayment $payment, array $allocations): SupplierPayment
    {
        if ($allocations === []) {
            return $payment;
        }

        return DB::transaction(function () use ($payment, $allocations): SupplierPayment {
            /** @var SupplierPayment $lockedPayment */
            $lockedPayment = SupplierPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($lockedPayment->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('PAYMENT_NOT_POSTED', 'Only posted payments can be allocated.');
            }

            ksort($allocations);
            $invoices = PurchaseInvoice::query()->whereIn('id', array_keys($allocations))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $requestedTotal = BigDecimal::zero();
            foreach ($allocations as $invoiceId => $amount) {
                $amount = Decimal::money($amount);
                $invoice = $invoices->get($invoiceId) ?? throw new BusinessRuleException('INVOICE_NOT_FOUND', "Invoice #{$invoiceId} was not found.");

                if ((int) $invoice->supplier_id !== (int) $lockedPayment->supplier_id) {
                    throw new BusinessRuleException('ALLOCATION_SUPPLIER_MISMATCH', "Invoice {$invoice->invoice_number} belongs to another supplier.");
                }
                if ($invoice->status !== DocumentStatus::Posted) {
                    throw new BusinessRuleException('INVOICE_NOT_POSTED', "Invoice {$invoice->invoice_number} is not posted.");
                }
                if (! $amount->isPositive()) {
                    throw new BusinessRuleException('ALLOCATION_AMOUNT_INVALID', 'Allocation amounts must be greater than zero.');
                }
                if ($amount->isGreaterThan($invoice->balance_due)) {
                    throw new BusinessRuleException('ALLOCATION_EXCEEDS_BALANCE', "Allocation of {$amount} exceeds the balance {$invoice->balance_due} of invoice {$invoice->invoice_number}.");
                }
                $requestedTotal = $requestedTotal->plus($amount);
            }

            if ($requestedTotal->isGreaterThan($lockedPayment->unallocated_amount)) {
                throw new BusinessRuleException('ALLOCATION_EXCEEDS_PAYMENT', "Allocations ({$requestedTotal}) exceed the unallocated payment amount ({$lockedPayment->unallocated_amount}).");
            }

            foreach ($allocations as $invoiceId => $amount) {
                $amount = Decimal::money($amount);
                SupplierPaymentAllocation::query()->create([
                    'supplier_payment_id' => $lockedPayment->id,
                    'purchase_invoice_id' => $invoiceId,
                    'amount' => (string) $amount,
                    'status' => 'active',
                ]);
                $this->applyToInvoice($invoices->get($invoiceId), $amount);
            }

            $lockedPayment->forceFill([
                'allocated_amount' => (string) Decimal::money(Decimal::of($lockedPayment->allocated_amount)->plus($requestedTotal)),
                'unallocated_amount' => (string) Decimal::money(Decimal::of($lockedPayment->unallocated_amount)->minus($requestedTotal)),
            ])->save();

            $this->auditLogger->record('supplier_payment_allocated', 'purchasing', $lockedPayment, newValues: [
                'allocations' => array_map(fn ($amount) => (string) Decimal::money($amount), $allocations),
            ]);

            return $lockedPayment;
        });
    }

    /** Allocates the unallocated amount to the supplier's oldest open invoices (by due date). */
    public function autoAllocate(SupplierPayment $payment): SupplierPayment
    {
        $remaining = Decimal::of($payment->fresh()?->unallocated_amount);
        $plan = [];

        $openInvoices = PurchaseInvoice::query()
            ->where('supplier_id', $payment->supplier_id)
            ->where('status', DocumentStatus::Posted)
            ->where('balance_due', '>', 0)
            ->orderBy('due_date')->orderBy('id')
            ->get(['id', 'balance_due']);

        foreach ($openInvoices as $invoice) {
            if (! $remaining->isPositive()) {
                break;
            }
            $amount = $remaining->isLessThan($invoice->balance_due) ? $remaining : Decimal::of($invoice->balance_due);
            $plan[(int) $invoice->id] = (string) Decimal::money($amount);
            $remaining = $remaining->minus($amount);
        }

        return $this->allocate($payment, $plan);
    }

    public function reverse(SupplierPayment $payment, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $reason): SupplierPayment {
            /** @var SupplierPayment $locked */
            $locked = SupplierPayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($locked->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('DOCUMENT_NOT_POSTED', 'Only posted payments can be reversed.', status: 409);
            }

            $cheque = $locked->cheque_id !== null ? Cheque::query()->lockForUpdate()->find($locked->cheque_id) : null;
            if ($cheque !== null && $cheque->status === Cheque::CLEARED) {
                throw new BusinessRuleException('CHEQUE_ALREADY_CLEARED', "Cheque {$cheque->cheque_number} has already cleared the bank, so the payment cannot be reversed.", status: 409);
            }

            $original = $this->journals->findBySource(SupplierPayment::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this payment was not found.');
            $reversal = $this->journals->reverse($original, "Supplier payment {$locked->payment_number} reversed: {$reason}");

            $active = SupplierPaymentAllocation::query()
                ->where('supplier_payment_id', $locked->id)->where('status', 'active')->orderBy('purchase_invoice_id')->get();
            $invoices = PurchaseInvoice::query()->whereIn('id', $active->pluck('purchase_invoice_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($active as $allocation) {
                $this->applyToInvoice($invoices->get($allocation->purchase_invoice_id), Decimal::of($allocation->amount)->negated());
                $allocation->forceFill(['status' => 'reversed', 'reversed_at' => now()])->save();
            }

            $this->supplierLedger->record(
                (int) $locked->supplier_id, $reversal->entry_date->toDateString(), SupplierPayment::SOURCE_TYPE,
                (int) $locked->id, $locked->payment_number, BigDecimal::zero(), Decimal::of($locked->amount), (int) $reversal->id,
                "Reversal of supplier payment {$locked->payment_number}",
            );

            $cheque?->forceFill(['status' => Cheque::CANCELLED, 'returned_on' => now()->toDateString(), 'return_reason' => mb_substr($reason, 0, 255)])->save();

            $locked->forceFill([
                'status' => DocumentStatus::Reversed,
                'allocated_amount' => '0',
                'unallocated_amount' => (string) $locked->amount,
                'reversed_at' => now(),
                'reversed_by' => Auth::id(),
                'reversal_reason' => mb_substr($reason, 0, 500),
            ])->save();
            $this->auditLogger->record('supplier_payment_reversed', 'purchasing', $locked, ['status' => 'posted'], ['status' => 'reversed'], $reason);

            return $locked;
        });
    }

    private function applyToInvoice(PurchaseInvoice $invoice, BigDecimal $amount): void
    {
        $paid = Decimal::money(Decimal::of($invoice->amount_paid)->plus($amount));
        $balance = Decimal::money(Decimal::of($invoice->grand_total)->minus($paid)->minus($invoice->amount_credited));

        $invoice->forceFill([
            'amount_paid' => (string) $paid,
            'balance_due' => (string) $balance,
            'payment_status' => match (true) {
                $balance->isZero() => PaymentStatus::Paid,
                $paid->isPositive() || Decimal::of($invoice->amount_credited)->isPositive() => PaymentStatus::Partial,
                default => PaymentStatus::Unpaid,
            },
        ])->save();
    }
}
