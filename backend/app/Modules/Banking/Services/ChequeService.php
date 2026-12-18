<?php

namespace App\Modules\Banking\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Banking\Models\BankDeposit;
use App\Modules\Banking\Models\Cheque;
use App\Modules\Collections\Models\CustomerReceiptPayment;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Life of a cheque after it is registered.
 *
 * Received cheques sit in the account that took them (custody), then:
 *   deposit   Dr Cheques in hand (undeposited)   Cr custody account       (a deposit slip is recorded)
 *   clear     Dr bank account                    Cr Cheques in hand
 *   return    Dr Accounts receivable             Cr whichever account holds it now,
 *             and the invoices the cheque paid become payable again.
 * Issued cheques post when the supplier payment posts; here they are only cleared, or
 * cancelled by reversing that payment.
 */
class ChequeService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly CustomerLedgerService $customerLedger,
        private readonly CustomerReceiptService $receipts,
        private readonly SupplierPaymentService $supplierPayments,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Takes received cheques that are in hand to a bank account on one deposit slip. Every
     * cheque must be held in the same account, and a post-dated cheque cannot be deposited
     * before its date.
     *
     * @param  list<int>  $chequeIds
     */
    public function deposit(array $chequeIds, int $bankAccountId, string $depositDate, ?string $slipNumber): BankDeposit
    {
        return DB::transaction(function () use ($chequeIds, $bankAccountId, $depositDate, $slipNumber): BankDeposit {
            $cheques = Cheque::query()->whereIn('id', $chequeIds)->orderBy('id')->lockForUpdate()->get();
            if ($cheques->count() !== count(array_unique($chequeIds))) {
                throw new BusinessRuleException('CHEQUE_NOT_FOUND', 'One of the selected cheques was not found.');
            }
            foreach ($cheques as $cheque) {
                if ($cheque->direction !== Cheque::RECEIVED || $cheque->status !== Cheque::IN_HAND) {
                    throw new BusinessRuleException('CHEQUE_NOT_IN_HAND', "Cheque {$cheque->cheque_number} is {$cheque->status} and cannot be deposited.", status: 409);
                }
                if ($cheque->cheque_date->toDateString() > $depositDate) {
                    throw new BusinessRuleException('CHEQUE_NOT_YET_DUE', "Cheque {$cheque->cheque_number} is dated {$cheque->cheque_date->toDateString()} and cannot be deposited before then.");
                }
            }

            $custodyIds = $cheques->pluck('custody_account_id')->unique();
            if ($custodyIds->count() !== 1) {
                throw new BusinessRuleException('CHEQUES_DIFFERENT_CUSTODY', 'Deposit cheques held in one account at a time.');
            }
            $custody = CashBankAccount::query()->findOrFail($custodyIds->first());
            $bank = CashBankAccount::query()->findOrFail($bankAccountId);
            if ($bank->account_kind !== 'bank' || ! $bank->is_active) {
                throw new BusinessRuleException('DEPOSIT_ACCOUNT_INVALID', 'Cheques are deposited into an active bank account.');
            }

            $total = Decimal::money(Decimal::sum($cheques->pluck('amount')));
            $deposit = BankDeposit::query()->create([
                'deposit_number' => $this->numbers->next('bank_deposit', $depositDate, (int) $bank->branch_id),
                'cash_bank_account_id' => $bank->id,
                'from_cash_bank_account_id' => $custody->id,
                'deposit_date' => $depositDate,
                'slip_number' => $slipNumber,
                'total_amount' => (string) $total,
                'status' => 'posted',
                'deposited_by' => Auth::id(),
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);
            foreach ($cheques as $cheque) {
                $deposit->items()->create(['cheque_id' => $cheque->id, 'amount' => $cheque->amount]);
            }

            $narration = "Cheque deposit {$deposit->deposit_number}".($slipNumber ? " (slip {$slipNumber})" : '');
            $this->journals->post(new JournalEntryData(
                branchId: (int) $bank->branch_id,
                entryDate: $depositDate,
                source: JournalSource::BankTransaction,
                narration: $narration,
                lines: [
                    JournalLineData::debit($this->accounts->idFor(AccountMappingKey::UndepositedCheques), $total, $narration),
                    JournalLineData::credit((int) $custody->gl_account_id, $total, $narration, ['cash_bank_account_id' => (int) $custody->id]),
                ],
                sourceType: BankDeposit::SOURCE_TYPE,
                sourceId: (int) $deposit->id,
                sourceEvent: 'posting',
                sourceReference: $deposit->deposit_number,
            ));

            foreach ($cheques as $cheque) {
                $cheque->forceFill(['status' => Cheque::DEPOSITED, 'deposited_to_account_id' => $bank->id, 'deposited_on' => $depositDate, 'bank_deposit_id' => $deposit->id])->save();
            }
            $this->auditLogger->record('cheques_deposited', 'banking', $deposit, newValues: [
                'deposit_number' => $deposit->deposit_number, 'cheques' => $cheques->pluck('cheque_number')->all(), 'total' => (string) $total,
            ]);

            return $deposit;
        });
    }

    /** The bank confirmed the cheque. A received cheque moves into the bank balance. */
    public function clear(Cheque $cheque, string $clearedOn): Cheque
    {
        return DB::transaction(function () use ($cheque, $clearedOn): Cheque {
            /** @var Cheque $locked */
            $locked = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);

            if ($locked->direction === Cheque::ISSUED) {
                if ($locked->status !== Cheque::ISSUED_STATUS) {
                    throw new BusinessRuleException('CHEQUE_NOT_ISSUED', "Cheque {$locked->cheque_number} is {$locked->status}.", status: 409);
                }
                $locked->forceFill(['status' => Cheque::CLEARED, 'cleared_on' => $clearedOn])->save();
                $this->auditLogger->record('cheque_cleared', 'banking', $locked, ['status' => 'issued'], ['status' => 'cleared']);

                return $locked;
            }

            if ($locked->status !== Cheque::DEPOSITED) {
                throw new BusinessRuleException('CHEQUE_NOT_DEPOSITED', "Cheque {$locked->cheque_number} is {$locked->status}. Only a deposited cheque can clear.", status: 409);
            }
            if ($clearedOn < $locked->deposited_on->toDateString()) {
                throw new BusinessRuleException('CLEARING_BEFORE_DEPOSIT', 'A cheque cannot clear before the day it was deposited.');
            }
            $bank = CashBankAccount::query()->findOrFail($locked->deposited_to_account_id);
            $narration = "Cheque {$locked->cheque_number} cleared";

            $this->journals->post(new JournalEntryData(
                branchId: (int) $bank->branch_id,
                entryDate: $clearedOn,
                source: JournalSource::BankTransaction,
                narration: $narration,
                lines: [
                    JournalLineData::debit((int) $bank->gl_account_id, $locked->amount, $narration, ['cash_bank_account_id' => (int) $bank->id]),
                    JournalLineData::credit($this->accounts->idFor(AccountMappingKey::UndepositedCheques), $locked->amount, $narration),
                ],
                sourceType: Cheque::SOURCE_TYPE,
                sourceId: (int) $locked->id,
                sourceEvent: 'clearing',
                sourceReference: $locked->cheque_number,
            ));

            $locked->forceFill(['status' => Cheque::CLEARED, 'cleared_on' => $clearedOn])->save();
            $this->auditLogger->record('cheque_cleared', 'banking', $locked, ['status' => 'deposited'], ['status' => 'cleared']);

            return $locked;
        });
    }

    /**
     * A received cheque bounced. The customer owes the money again: the amount goes back to
     * receivables from wherever the cheque was, and the invoices it paid reopen.
     */
    public function returnCheque(Cheque $cheque, string $returnedOn, string $reason): Cheque
    {
        return DB::transaction(function () use ($cheque, $returnedOn, $reason): Cheque {
            /** @var Cheque $locked */
            $locked = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);
            if ($locked->direction !== Cheque::RECEIVED) {
                throw new BusinessRuleException('CHEQUE_NOT_RECEIVED', 'Only a cheque received from a customer can be returned. Cancel an issued cheque instead.');
            }
            if (! in_array($locked->status, [Cheque::IN_HAND, Cheque::DEPOSITED, Cheque::CLEARED], true)) {
                throw new BusinessRuleException('CHEQUE_NOT_RETURNABLE', "Cheque {$locked->cheque_number} is already {$locked->status}.", status: 409);
            }

            $holder = match ($locked->status) {
                Cheque::IN_HAND => CashBankAccount::query()->findOrFail($locked->custody_account_id),
                Cheque::CLEARED => CashBankAccount::query()->findOrFail($locked->deposited_to_account_id),
                default => null,
            };
            $creditAccountId = $holder !== null ? (int) $holder->gl_account_id : $this->accounts->idFor(AccountMappingKey::UndepositedCheques);
            $dims = ['customer_id' => (int) $locked->customer_id];
            $narration = "Cheque {$locked->cheque_number} returned: {$reason}";

            $tender = CustomerReceiptPayment::query()->where('cheque_id', $locked->id)->first();
            $receipt = $tender?->receipt()->first();
            $branchId = $receipt?->branch_id ?? ($holder?->branch_id ?? CashBankAccount::query()->findOrFail($locked->custody_account_id)->branch_id);

            $journal = $this->journals->post(new JournalEntryData(
                branchId: (int) $branchId,
                entryDate: $returnedOn,
                source: JournalSource::BankTransaction,
                narration: $narration,
                lines: [
                    JournalLineData::debit($this->accounts->idFor(AccountMappingKey::AccountsReceivable), $locked->amount, $narration, $dims),
                    JournalLineData::credit($creditAccountId, $locked->amount, $narration, $dims + ($holder !== null ? ['cash_bank_account_id' => (int) $holder->id] : [])),
                ],
                sourceType: Cheque::SOURCE_TYPE,
                sourceId: (int) $locked->id,
                sourceEvent: 'return',
                sourceReference: $locked->cheque_number,
            ));

            $this->customerLedger->record(
                (int) $locked->customer_id, $returnedOn, Cheque::SOURCE_TYPE, (int) $locked->id, $locked->cheque_number,
                Decimal::of($locked->amount), BigDecimal::zero(), (int) $journal->id,
                $receipt?->sales_representative_id !== null ? (int) $receipt->sales_representative_id : null, $narration,
            );
            if ($receipt !== null) {
                $this->receipts->absorbReturnedTender($receipt, Decimal::of($locked->amount));
            }

            $before = $locked->status;
            $locked->forceFill(['status' => Cheque::RETURNED, 'returned_on' => $returnedOn, 'return_reason' => mb_substr($reason, 0, 255)])->save();
            $this->auditLogger->record('cheque_returned', 'banking', $locked, ['status' => $before], ['status' => 'returned'], $reason);

            return $locked;
        });
    }

    /** Cancels an issued cheque that was not presented, by reversing the supplier payment that wrote it. */
    public function cancelIssued(Cheque $cheque, string $reason): Cheque
    {
        return DB::transaction(function () use ($cheque, $reason): Cheque {
            if ($cheque->direction !== Cheque::ISSUED || $cheque->status !== Cheque::ISSUED_STATUS) {
                throw new BusinessRuleException('CHEQUE_NOT_CANCELLABLE', "Cheque {$cheque->cheque_number} is {$cheque->status} and cannot be cancelled.", status: 409);
            }
            $payment = SupplierPayment::query()->where('cheque_id', $cheque->id)->first()
                ?? throw new BusinessRuleException('PAYMENT_NOT_FOUND', 'The supplier payment of this cheque was not found.');
            $this->supplierPayments->reverse($payment, $reason);

            return $cheque->refresh();
        });
    }
}
