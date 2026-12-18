<?php

namespace App\Modules\Banking\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Reports\LedgerQuery;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Banking\Models\BankDeposit;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Services\AttachmentService;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Takes cash from a cash account (cash in hand, a representative's float) to a bank account.
 * Posts Dr bank, Cr cash, and keeps a photo of the bank's deposit slip as evidence.
 */
class CashDepositService
{
    public const SLIP_CATEGORY = 'deposit_slip';

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly JournalPostingService $journals,
        private readonly AttachmentService $attachments,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function deposit(int $fromAccountId, int $bankAccountId, string $depositDate, string $amount, ?string $slipNumber, ?string $notes, ?UploadedFile $slipImage): BankDeposit
    {
        $money = Decimal::money($amount);
        if (! $money->isPositive()) {
            throw new BusinessRuleException('DEPOSIT_AMOUNT_INVALID', 'The deposit amount must be more than zero.');
        }

        return DB::transaction(function () use ($fromAccountId, $bankAccountId, $depositDate, $money, $slipNumber, $notes, $slipImage): BankDeposit {
            $from = CashBankAccount::query()->findOrFail($fromAccountId);
            $bank = CashBankAccount::query()->findOrFail($bankAccountId);
            if ($from->account_kind !== 'cash' || ! $from->is_active) {
                throw new BusinessRuleException('DEPOSIT_SOURCE_INVALID', 'Cash is deposited from an active cash account.');
            }
            if ($bank->account_kind !== 'bank' || ! $bank->is_active) {
                throw new BusinessRuleException('DEPOSIT_ACCOUNT_INVALID', 'Cash is deposited into an active bank account.');
            }
            if ((int) $from->branch_id !== (int) $bank->branch_id) {
                throw new BusinessRuleException('DEPOSIT_BRANCH_MISMATCH', 'The cash and bank accounts belong to different branches.');
            }

            $onHand = Decimal::money($this->balance($from, $depositDate));
            if ($money->isGreaterThan($onHand)) {
                throw new BusinessRuleException('DEPOSIT_EXCEEDS_CASH', "{$from->name} holds only {$onHand} on {$depositDate}.", status: 409);
            }

            $deposit = BankDeposit::query()->create([
                'deposit_number' => $this->numbers->next('bank_deposit', $depositDate, (int) $bank->branch_id),
                'deposit_type' => 'cash',
                'cash_bank_account_id' => $bank->id,
                'from_cash_bank_account_id' => $from->id,
                'deposit_date' => $depositDate,
                'slip_number' => $slipNumber,
                'notes' => $notes,
                'total_amount' => (string) $money,
                'status' => 'posted',
                'deposited_by' => Auth::id(),
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            $narration = "Cash deposit {$deposit->deposit_number}".($slipNumber ? " (slip {$slipNumber})" : '');
            $this->journals->post(new JournalEntryData(
                branchId: (int) $bank->branch_id,
                entryDate: $depositDate,
                source: JournalSource::BankTransaction,
                narration: $narration,
                lines: [
                    JournalLineData::debit((int) $bank->gl_account_id, $money, $narration, ['cash_bank_account_id' => (int) $bank->id]),
                    JournalLineData::credit((int) $from->gl_account_id, $money, $narration, ['cash_bank_account_id' => (int) $from->id]),
                ],
                sourceType: BankDeposit::SOURCE_TYPE,
                sourceId: (int) $deposit->id,
                sourceEvent: 'posting',
                sourceReference: $deposit->deposit_number,
            ));

            if ($slipImage !== null) {
                $this->attachments->store($deposit, $slipImage, self::SLIP_CATEGORY);
            }
            $this->auditLogger->record('cash_deposit_posted', 'banking', $deposit, newValues: [
                'deposit_number' => $deposit->deposit_number, 'amount' => (string) $money, 'from' => $from->code, 'to' => $bank->code,
            ]);

            return $deposit;
        });
    }

    /** Adds (or replaces the view of) the bank's slip photo on a deposit already posted. */
    public function attachSlip(BankDeposit $deposit, UploadedFile $file): Attachment
    {
        return DB::transaction(function () use ($deposit, $file): Attachment {
            $attachment = $this->attachments->store($deposit, $file, self::SLIP_CATEGORY);
            $this->auditLogger->record('deposit_slip_attached', 'banking', $deposit, newValues: ['file' => $attachment->original_name]);

            return $attachment;
        });
    }

    public function reverse(BankDeposit $deposit, string $reason): BankDeposit
    {
        return DB::transaction(function () use ($deposit, $reason): BankDeposit {
            /** @var BankDeposit $locked */
            $locked = BankDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            if ($locked->deposit_type !== 'cash') {
                throw new BusinessRuleException('DEPOSIT_HAS_CHEQUES', 'A cheque deposit is undone by returning its cheques.', status: 409);
            }
            if ($locked->status !== 'posted') {
                throw new BusinessRuleException('DEPOSIT_NOT_POSTED', 'Only a posted deposit can be reversed.', status: 409);
            }

            $original = $this->journals->findBySource(BankDeposit::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this deposit was not found.');
            $this->journals->reverse($original, "Cash deposit {$locked->deposit_number} reversed: {$reason}");

            $locked->forceFill([
                'status' => 'reversed',
                'reversed_at' => now(),
                'reversed_by' => Auth::id(),
                'reversal_reason' => mb_substr($reason, 0, 500),
            ])->save();
            $this->auditLogger->record('cash_deposit_reversed', 'banking', $locked, newValues: ['reason' => $reason]);

            return $locked;
        });
    }

    private function balance(CashBankAccount $account, string $asOf): string
    {
        return (string) LedgerQuery::lines((int) $account->branch_id)
            ->where('l.account_id', $account->gl_account_id)
            ->where('l.entry_date', '<=', $asOf)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS net')
            ->value('net');
    }
}
