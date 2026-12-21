<?php

namespace App\Modules\Collections\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Banking\Models\Cheque;
use App\Modules\Banking\Services\ChequeRegistrar;
use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Models\CustomerReceiptAllocation;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Models\SalesInvoice;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Customer receipts and accounts-receivable allocation.
 *
 *  - Posting:     Dr cash/bank account of each tender   Cr Accounts receivable   (+ customer ledger credit)
 *  - Allocation:  links receipt money to invoices (partial, multiple invoices per receipt,
 *                 multiple receipts per invoice). Invoice and receipt rows are locked in id
 *                 order, so concurrent allocations can never over-allocate.
 *  - Reversal:    reverses the journal, voids allocations and restores invoice balances.
 * Unallocated money remains a credit on the customer's account (advance).
 *
 * A receipt can also pay the customer's opening balance (the old outstanding brought from the
 * previous system). That needs no journal: the posting journal already credited receivables. The
 * amount is kept in opening_allocated_amount, which lowers what is still open of the opening
 * balance until it reaches zero.
 */
class CustomerReceiptService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly CustomerLedgerService $customerLedger,
        private readonly CustomerOpeningBalanceService $openingBalances,
        private readonly ChequeRegistrar $cheques,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{branch_id: int, customer_id: int, receipt_date: string, sales_representative_id?: int|null, daily_sales_session_id?: int|null, cash_sale_invoice_id?: int|null, notes?: string|null, origin?: string, client_reference?: string|null, mobile_device_id?: int|null, payments: array<array-key, array{payment_method_id: int, cash_bank_account_id: int, amount: string, cheque_id?: int|null, reference?: string|null}>}  $data
     */
    public function create(array $data): CustomerReceipt
    {
        if (! empty($data['client_reference'])) {
            $existing = CustomerReceipt::query()->where('client_reference', $data['client_reference'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($data): CustomerReceipt {
            $total = Decimal::money(Decimal::sum(array_column($data['payments'], 'amount')));
            if (! $total->isPositive()) {
                throw new BusinessRuleException('RECEIPT_AMOUNT_INVALID', 'The receipt total must be greater than zero.');
            }

            $receipt = CustomerReceipt::query()->create([
                'receipt_number' => $this->numbers->next('customer_receipt', $data['receipt_date'], (int) $data['branch_id']),
                'branch_id' => $data['branch_id'],
                'customer_id' => $data['customer_id'],
                'sales_representative_id' => $data['sales_representative_id'] ?? null,
                'daily_sales_session_id' => $data['daily_sales_session_id'] ?? null,
                'cash_sale_invoice_id' => $data['cash_sale_invoice_id'] ?? null,
                'receipt_date' => $data['receipt_date'],
                'currency_code' => config('erp.base_currency'),
                'total_amount' => (string) $total,
                'allocated_amount' => '0',
                'opening_allocated_amount' => '0',
                'unallocated_amount' => (string) $total,
                'status' => DocumentStatus::Draft,
                'origin' => $data['origin'] ?? 'web',
                'client_reference' => $data['client_reference'] ?? null,
                'mobile_device_id' => $data['mobile_device_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $methods = PaymentMethod::query()->whereIn('id', array_column($data['payments'], 'payment_method_id'))->get()->keyBy('id');
            foreach (array_values($data['payments']) as $index => $payment) {
                $chequeId = $payment['cheque_id'] ?? null;
                if ($chequeId === null && $methods->get($payment['payment_method_id'])?->method_type === 'cheque') {
                    $chequeId = $this->cheques->received(
                        (int) $data['customer_id'],
                        (string) ($payment['reference'] ?? ''),
                        (string) Decimal::money($payment['amount']),
                        $data['receipt_date'],
                        CashBankAccount::query()->findOrFail($payment['cash_bank_account_id']),
                        ['cheque_date' => $payment['cheque_date'] ?? null, 'bank_id' => $payment['bank_id'] ?? null, 'drawer_name' => $payment['drawer_name'] ?? null],
                    )->id;
                }
                $receipt->payments()->create([
                    'line_number' => $index + 1,
                    'payment_method_id' => $payment['payment_method_id'],
                    'cash_bank_account_id' => $payment['cash_bank_account_id'],
                    'cheque_id' => $chequeId,
                    'amount' => (string) Decimal::money($payment['amount']),
                    'reference' => $payment['reference'] ?? null,
                ]);
            }

            $this->auditLogger->record('customer_receipt_created', 'collections', $receipt, newValues: [
                'receipt_number' => $receipt->receipt_number, 'total' => (string) $total, 'origin' => $receipt->origin,
            ]);

            return $receipt;
        });
    }

    public function post(CustomerReceipt $receipt): CustomerReceipt
    {
        return DB::transaction(function () use ($receipt): CustomerReceipt {
            /** @var CustomerReceipt $locked */
            $locked = CustomerReceipt::query()->with('payments')->lockForUpdate()->findOrFail($receipt->id);
            if ($locked->status !== DocumentStatus::Draft) {
                throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "Receipt {$locked->receipt_number} is already {$locked->status->value}.", status: 409);
            }

            $accounts = CashBankAccount::query()->whereIn('id', $locked->payments->pluck('cash_bank_account_id'))->get()->keyBy('id');
            $dims = [
                'customer_id' => (int) $locked->customer_id,
                'sales_representative_id' => $locked->sales_representative_id !== null ? (int) $locked->sales_representative_id : null,
            ];
            $narration = "Customer receipt {$locked->receipt_number}";

            $lines = [];
            foreach ($locked->payments as $payment) {
                $account = $accounts->get($payment->cash_bank_account_id);
                if ($account === null || ! $account->is_active) {
                    throw new BusinessRuleException('CASH_ACCOUNT_INACTIVE', 'A receiving cash/bank account is inactive.');
                }
                $lines[] = JournalLineData::debit((int) $account->gl_account_id, $payment->amount, $narration, $dims + ['cash_bank_account_id' => (int) $account->id]);
            }
            $lines[] = JournalLineData::credit($this->accounts->idFor(AccountMappingKey::AccountsReceivable), $locked->total_amount, $narration, $dims);

            $journal = $this->journals->post(new JournalEntryData(
                branchId: (int) $locked->branch_id,
                entryDate: $locked->receipt_date->toDateString(),
                source: JournalSource::CustomerReceipt,
                narration: $narration,
                lines: $lines,
                sourceType: CustomerReceipt::SOURCE_TYPE,
                sourceId: (int) $locked->id,
                sourceEvent: 'posting',
                sourceReference: $locked->receipt_number,
            ));

            $this->customerLedger->record(
                (int) $locked->customer_id, $locked->receipt_date->toDateString(), CustomerReceipt::SOURCE_TYPE,
                (int) $locked->id, $locked->receipt_number, BigDecimal::zero(), Decimal::of($locked->total_amount),
                (int) $journal->id, $dims['sales_representative_id'], $narration,
            );

            $locked->forceFill(['status' => DocumentStatus::Posted, 'posted_at' => now(), 'posted_by' => Auth::id()])->save();
            $this->auditLogger->record('customer_receipt_posted', 'collections', $locked, newValues: [
                'receipt_number' => $locked->receipt_number, 'journal_entry' => $journal->entry_number,
            ]);

            return $locked;
        });
    }

    /**
     * Allocates a posted receipt to invoices of the same customer.
     *
     * @param  array<int, string>  $allocations  sales_invoice_id => amount
     */
    public function allocate(CustomerReceipt $receipt, array $allocations): CustomerReceipt
    {
        if ($allocations === []) {
            return $receipt;
        }

        return DB::transaction(function () use ($receipt, $allocations): CustomerReceipt {
            /** @var CustomerReceipt $lockedReceipt */
            $lockedReceipt = CustomerReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($lockedReceipt->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('RECEIPT_NOT_POSTED', 'Only posted receipts can be allocated.');
            }

            ksort($allocations);
            $invoices = SalesInvoice::query()->whereIn('id', array_keys($allocations))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $requestedTotal = BigDecimal::zero();
            foreach ($allocations as $invoiceId => $amount) {
                $amount = Decimal::money($amount);
                $invoice = $invoices->get($invoiceId) ?? throw new BusinessRuleException('INVOICE_NOT_FOUND', "Invoice #{$invoiceId} was not found.");

                if ((int) $invoice->customer_id !== (int) $lockedReceipt->customer_id) {
                    throw new BusinessRuleException('ALLOCATION_CUSTOMER_MISMATCH', "Invoice {$invoice->invoice_number} belongs to another customer.");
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

            if ($requestedTotal->isGreaterThan($lockedReceipt->unallocated_amount)) {
                throw new BusinessRuleException('ALLOCATION_EXCEEDS_RECEIPT', "Allocations ({$requestedTotal}) exceed the unallocated receipt amount ({$lockedReceipt->unallocated_amount}).");
            }

            foreach ($allocations as $invoiceId => $amount) {
                $amount = Decimal::money($amount);
                $invoice = $invoices->get($invoiceId);

                CustomerReceiptAllocation::query()->create([
                    'customer_receipt_id' => $lockedReceipt->id,
                    'sales_invoice_id' => $invoice->id,
                    'amount' => (string) $amount,
                    'status' => 'active',
                ]);

                $this->applyToInvoice($invoice, $amount);
            }

            $lockedReceipt->forceFill([
                'allocated_amount' => (string) Decimal::money(Decimal::of($lockedReceipt->allocated_amount)->plus($requestedTotal)),
                'unallocated_amount' => (string) Decimal::money(Decimal::of($lockedReceipt->unallocated_amount)->minus($requestedTotal)),
            ])->save();

            $this->auditLogger->record('customer_receipt_allocated', 'collections', $lockedReceipt, newValues: [
                'allocations' => array_map(fn ($amount) => (string) Decimal::money($amount), $allocations),
            ]);

            return $lockedReceipt;
        });
    }

    /**
     * Uses part of a posted receipt to pay the customer's opening balance.
     */
    public function allocateToOpeningBalance(CustomerReceipt $receipt, string $amount): CustomerReceipt
    {
        $value = Decimal::money($amount);
        if ($value->isZero()) {
            return $receipt;
        }

        return DB::transaction(function () use ($receipt, $value): CustomerReceipt {
            /** @var CustomerReceipt $locked */
            $locked = CustomerReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($locked->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('RECEIPT_NOT_POSTED', 'Only posted receipts can be allocated.');
            }
            if (! $value->isPositive()) {
                throw new BusinessRuleException('ALLOCATION_AMOUNT_INVALID', 'Allocation amounts must be greater than zero.');
            }

            // Two receipts of one customer must not both pay the same open amount.
            Customer::query()->lockForUpdate()->findOrFail($locked->customer_id);
            $open = Decimal::money($this->openingBalances->outstanding((int) $locked->customer_id));
            if ($value->isGreaterThan($open)) {
                throw new BusinessRuleException('OPENING_BALANCE_EXCEEDED', "The payment of {$value} is more than the {$open} still open of the opening balance.");
            }
            if ($value->isGreaterThan($locked->unallocated_amount)) {
                throw new BusinessRuleException('ALLOCATION_EXCEEDS_RECEIPT', "Allocations ({$value}) exceed the unallocated receipt amount ({$locked->unallocated_amount}).");
            }

            $locked->forceFill([
                'opening_allocated_amount' => (string) Decimal::money(Decimal::of($locked->opening_allocated_amount)->plus($value)),
                'unallocated_amount' => (string) Decimal::money(Decimal::of($locked->unallocated_amount)->minus($value)),
            ])->save();

            $this->auditLogger->record('customer_receipt_opening_balance_paid', 'collections', $locked, newValues: [
                'amount' => (string) $value, 'opening_balance_still_open' => (string) $open->minus($value),
            ]);

            return $locked;
        });
    }

    /**
     * Allocates the unallocated amount to what the customer owes, oldest first: the opening
     * balance brought from the previous system, then open invoices by due date.
     */
    public function autoAllocate(CustomerReceipt $receipt): CustomerReceipt
    {
        $fresh = $receipt->fresh();
        $open = Decimal::of($this->openingBalances->outstanding((int) $receipt->customer_id));
        $unallocated = Decimal::of($fresh?->unallocated_amount);
        if ($open->isPositive() && $unallocated->isPositive()) {
            $receipt = $this->allocateToOpeningBalance($receipt, (string) ($unallocated->isLessThan($open) ? $unallocated : $open));
        }

        $remaining = Decimal::of($receipt->fresh()?->unallocated_amount);
        $plan = [];

        $openInvoices = SalesInvoice::query()
            ->where('customer_id', $receipt->customer_id)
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

        return $this->allocate($receipt, $plan);
    }

    public function reverse(CustomerReceipt $receipt, string $reason): CustomerReceipt
    {
        return DB::transaction(function () use ($receipt, $reason): CustomerReceipt {
            /** @var CustomerReceipt $locked */
            $locked = CustomerReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($locked->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('DOCUMENT_NOT_POSTED', 'Only posted receipts can be reversed.', status: 409);
            }

            $moved = Cheque::query()->whereIn('id', $locked->payments()->whereNotNull('cheque_id')->pluck('cheque_id'))->where('status', '<>', Cheque::IN_HAND)->first();
            if ($moved !== null) {
                throw new BusinessRuleException('RECEIPT_CHEQUE_PROCESSED', "Cheque {$moved->cheque_number} of this receipt is already {$moved->status}, so the receipt cannot be reversed. Return the cheque from the cheque register instead.", status: 409);
            }

            $original = $this->journals->findBySource(CustomerReceipt::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this receipt was not found.');
            $reversal = $this->journals->reverse($original, "Receipt {$locked->receipt_number} reversed: {$reason}");

            $active = CustomerReceiptAllocation::query()
                ->where('customer_receipt_id', $locked->id)
                ->where('status', 'active')
                ->orderBy('sales_invoice_id')
                ->get();
            $invoices = SalesInvoice::query()->whereIn('id', $active->pluck('sales_invoice_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($active as $allocation) {
                $this->applyToInvoice($invoices->get($allocation->sales_invoice_id), Decimal::of($allocation->amount)->negated());
                $allocation->forceFill(['status' => 'reversed', 'reversed_at' => now()])->save();
            }

            $this->customerLedger->record(
                (int) $locked->customer_id, $reversal->entry_date->toDateString(), CustomerReceipt::SOURCE_TYPE,
                (int) $locked->id, $locked->receipt_number, Decimal::of($locked->total_amount), BigDecimal::zero(),
                (int) $reversal->id, $locked->sales_representative_id !== null ? (int) $locked->sales_representative_id : null,
                "Reversal of receipt {$locked->receipt_number}",
            );

            $locked->forceFill([
                'status' => DocumentStatus::Reversed,
                'allocated_amount' => '0',
                'opening_allocated_amount' => '0',
                'unallocated_amount' => (string) $locked->total_amount,
                'reversed_at' => now(),
                'reversed_by' => Auth::id(),
                'reversal_reason' => mb_substr($reason, 0, 500),
            ])->save();
            $this->auditLogger->record('customer_receipt_reversed', 'collections', $locked, ['status' => 'posted'], ['status' => 'reversed'], $reason);

            return $locked;
        });
    }

    /**
     * A tender of this receipt did not clear (a returned cheque). The money it brought in is
     * taken back from the unallocated part first, then from the newest invoice allocations,
     * so the invoices it paid become payable again. The journal and customer ledger entries
     * are written by the caller.
     */
    public function absorbReturnedTender(CustomerReceipt $receipt, BigDecimal $amount): void
    {
        /** @var CustomerReceipt $locked */
        $locked = CustomerReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
        $remaining = $amount;

        $fromUnallocated = $remaining->isLessThan($locked->unallocated_amount) ? $remaining : Decimal::of($locked->unallocated_amount);
        $remaining = $remaining->minus($fromUnallocated);

        $active = CustomerReceiptAllocation::query()->where('customer_receipt_id', $locked->id)->where('status', 'active')->orderByDesc('id')->get();
        $invoices = SalesInvoice::query()->whereIn('id', $active->pluck('sales_invoice_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $fromAllocations = BigDecimal::zero();

        foreach ($active as $allocation) {
            if (! $remaining->isPositive()) {
                break;
            }
            $take = $remaining->isLessThan($allocation->amount) ? $remaining : Decimal::of($allocation->amount);
            $this->applyToInvoice($invoices->get($allocation->sales_invoice_id), $take->negated());
            if ($take->isEqualTo($allocation->amount)) {
                $allocation->forceFill(['status' => 'reversed', 'reversed_at' => now()])->save();
            } else {
                $allocation->forceFill(['amount' => (string) Decimal::money(Decimal::of($allocation->amount)->minus($take))])->save();
            }
            $remaining = $remaining->minus($take);
            $fromAllocations = $fromAllocations->plus($take);
        }

        // What the invoices could not give back was paid to the opening balance, which opens again.
        $fromOpening = $remaining->isLessThan($locked->opening_allocated_amount) ? $remaining : Decimal::of($locked->opening_allocated_amount);

        $locked->forceFill([
            'unallocated_amount' => (string) Decimal::money(Decimal::of($locked->unallocated_amount)->minus($fromUnallocated)),
            'allocated_amount' => (string) Decimal::money(Decimal::of($locked->allocated_amount)->minus($fromAllocations)),
            'opening_allocated_amount' => (string) Decimal::money(Decimal::of($locked->opening_allocated_amount)->minus($fromOpening)),
        ])->save();
    }

    private function applyToInvoice(SalesInvoice $invoice, BigDecimal $amount): void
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
