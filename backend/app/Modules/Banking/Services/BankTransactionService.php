<?php

namespace App\Modules\Banking\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Banking\Models\BankTransaction;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Records what the bank did that the books did not know about: charges (Dr expense, Cr bank)
 * and interest (Dr bank, Cr income). Once posted the entry appears on the bank's ledger and
 * can be ticked in the reconciliation.
 */
class BankTransactionService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function record(int $bankAccountId, string $type, string $date, string $amount, int $counterAccountId, ?string $reference, ?string $description): BankTransaction
    {
        $money = Decimal::money($amount);
        if (! $money->isPositive()) {
            throw new BusinessRuleException('BANK_TRANSACTION_AMOUNT_INVALID', 'The amount must be more than zero.');
        }

        return DB::transaction(function () use ($bankAccountId, $type, $date, $money, $counterAccountId, $reference, $description): BankTransaction {
            $bank = CashBankAccount::query()->findOrFail($bankAccountId);
            if ($bank->account_kind !== 'bank' || ! $bank->is_active) {
                throw new BusinessRuleException('RECONCILIATION_ACCOUNT_INVALID', 'Choose an active bank account.');
            }
            $counter = Account::query()->findOrFail($counterAccountId);
            if (! $counter->is_active || ! $counter->allow_manual_entries || $counter->is_control_account) {
                throw new BusinessRuleException('COUNTER_ACCOUNT_INVALID', "Account {$counter->code} cannot be used for a bank {$type}.");
            }
            if ((int) $counter->id === (int) $bank->gl_account_id) {
                throw new BusinessRuleException('COUNTER_ACCOUNT_INVALID', 'The other side cannot be the bank account itself.');
            }

            $transaction = BankTransaction::query()->create([
                'transaction_number' => $this->numbers->next('bank_transaction', $date, (int) $bank->branch_id),
                'cash_bank_account_id' => $bank->id,
                'transaction_date' => $date,
                'transaction_type' => $type,
                'amount' => (string) $money,
                'counter_account_id' => $counter->id,
                'reference' => $reference,
                'description' => $description,
                'status' => 'posted',
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            $narration = ucfirst($type)." {$transaction->transaction_number}".($description ? ": {$description}" : '');
            $bankDims = ['cash_bank_account_id' => (int) $bank->id];
            $lines = $type === BankTransaction::CHARGE
                ? [JournalLineData::debit((int) $counter->id, $money, $narration), JournalLineData::credit((int) $bank->gl_account_id, $money, $narration, $bankDims)]
                : [JournalLineData::debit((int) $bank->gl_account_id, $money, $narration, $bankDims), JournalLineData::credit((int) $counter->id, $money, $narration)];

            $this->journals->post(new JournalEntryData(
                branchId: (int) $bank->branch_id,
                entryDate: $date,
                source: JournalSource::BankTransaction,
                narration: $narration,
                lines: $lines,
                sourceType: BankTransaction::SOURCE_TYPE,
                sourceId: (int) $transaction->id,
                sourceEvent: 'posting',
                sourceReference: $transaction->transaction_number,
            ));
            $this->auditLogger->record('bank_transaction_posted', 'banking', $transaction, newValues: ['number' => $transaction->transaction_number, 'type' => $type, 'amount' => (string) $money]);

            return $transaction;
        });
    }

    /**
     * Reverses a posted bank charge or interest. Refused while its ledger line is part of a
     * completed reconciliation; reopen that one first.
     */
    public function reverse(BankTransaction $transaction, string $reason): BankTransaction
    {
        return DB::transaction(function () use ($transaction, $reason): BankTransaction {
            /** @var BankTransaction $locked */
            $locked = BankTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($locked->status !== 'posted') {
                throw new BusinessRuleException('BANK_TRANSACTION_NOT_POSTED', 'Only a posted bank charge or interest can be reversed.', status: 409);
            }
            $original = $this->journals->findBySource(BankTransaction::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this bank transaction was not found.');

            $reconciled = DB::table('bank_reconciliation_lines as r')
                ->join('bank_reconciliations as b', 'b.id', '=', 'r.bank_reconciliation_id')
                ->join('journal_entry_lines as l', 'l.id', '=', 'r.journal_entry_line_id')
                ->where('l.journal_entry_id', $original->id)->where('b.status', 'completed')->exists();
            if ($reconciled) {
                throw new BusinessRuleException('BANK_TRANSACTION_RECONCILED', 'This transaction is part of a completed reconciliation. Reopen that reconciliation first.', status: 409);
            }

            $this->journals->reverse($original, ucfirst($locked->transaction_type)." {$locked->transaction_number} reversed: {$reason}");
            $locked->forceFill(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => Auth::id(), 'reversal_reason' => mb_substr($reason, 0, 500)])->save();
            $this->auditLogger->record('bank_transaction_reversed', 'banking', $locked, newValues: ['reason' => $reason]);

            return $locked;
        });
    }
}
