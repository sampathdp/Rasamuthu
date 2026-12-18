<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Loads the general-ledger opening balances of one branch from the previous system, as a single
 * journal dated the day before trading starts. Whatever the lines do not balance is taken to
 * Opening Balance Equity, which the accountant then moves to capital and retained earnings.
 *
 * Control accounts are refused: receivables, payables, inventory, tax and goods-received accounts
 * must come from their own subledgers (customer and supplier opening balances, stock opening),
 * otherwise the ledger and the subledger would disagree.
 */
class OpeningBalanceService
{
    public const SOURCE_TYPE = 'opening_balance';

    public function __construct(
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  list<array{account_code: string, debit?: string|null, credit?: string|null, cash_bank_account_id?: int|null}>  $lines
     * @return array{journal_entry: string|null, total_debit: string, total_credit: string, balancing_to_equity: string, lines: int}
     */
    public function import(int $branchId, string $asOf, array $lines, bool $validateOnly = false): array
    {
        if ($lines === []) {
            throw new BusinessRuleException('OPENING_BALANCE_EMPTY', 'There are no opening balance lines.');
        }
        $equityId = $this->accounts->idFor(AccountMappingKey::OpeningBalanceEquity);
        $codes = array_values(array_unique(array_column($lines, 'account_code')));
        $found = Account::query()->whereIn('code', $codes)->get()->keyBy('code');

        $journalLines = [];
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();
        $problems = [];
        foreach ($lines as $index => $line) {
            $n = $index + 1;
            $account = $found->get($line['account_code']);
            $d = Decimal::money($line['debit'] ?? '0');
            $c = Decimal::money($line['credit'] ?? '0');
            if ($account === null) {
                $problems[] = "Line {$n}: account {$line['account_code']} does not exist.";

                continue;
            }
            if ($account->is_control_account || ! $account->allow_manual_entries) {
                $problems[] = "Line {$n}: {$account->code} {$account->name} is a control account. Load it through its customer, supplier or stock opening balances.";
            }
            if ((int) $account->id === $equityId) {
                $problems[] = "Line {$n}: Opening Balance Equity is filled in automatically.";
            }
            if ($d->isNegative() || $c->isNegative() || $d->isZero() === $c->isZero()) {
                $problems[] = "Line {$n}: enter either a debit or a credit amount, more than zero.";

                continue;
            }
            $dims = [];
            if (! empty($line['cash_bank_account_id'])) {
                $bank = CashBankAccount::query()->find($line['cash_bank_account_id']);
                if ($bank === null || (int) $bank->gl_account_id !== (int) $account->id || (int) $bank->branch_id !== $branchId) {
                    $problems[] = "Line {$n}: the cash or bank account does not belong to {$account->code} in this branch.";
                } else {
                    $dims['cash_bank_account_id'] = (int) $bank->id;
                }
            }
            $journalLines[] = $d->isPositive()
                ? JournalLineData::debit((int) $account->id, $d, 'Opening balance', $dims)
                : JournalLineData::credit((int) $account->id, $c, 'Opening balance', $dims);
            $debit = $debit->plus($d);
            $credit = $credit->plus($c);
        }
        if ($problems !== []) {
            throw new BusinessRuleException('OPENING_BALANCE_INVALID', $problems[0], ['problems' => $problems], 422);
        }

        $difference = $debit->minus($credit);
        if (! $difference->isZero()) {
            $journalLines[] = $difference->isPositive()
                ? JournalLineData::credit($equityId, $difference, 'Opening balance equity')
                : JournalLineData::debit($equityId, $difference->abs(), 'Opening balance equity');
        }
        $summary = [
            'journal_entry' => null,
            'total_debit' => (string) Decimal::money($debit->max($credit)),
            'total_credit' => (string) Decimal::money($debit->max($credit)),
            'balancing_to_equity' => (string) Decimal::money($difference),
            'lines' => count($lines),
        ];
        if ($validateOnly) {
            return $summary;
        }

        return DB::transaction(function () use ($branchId, $asOf, $journalLines, $summary): array {
            $entry = $this->journals->post(new JournalEntryData(
                branchId: $branchId,
                entryDate: $asOf,
                source: JournalSource::OpeningBalance,
                narration: 'Opening balances',
                lines: $journalLines,
                sourceType: self::SOURCE_TYPE,
                sourceId: $branchId,
                sourceEvent: 'import-'.(JournalEntry::query()->where('source_type', self::SOURCE_TYPE)->where('source_id', $branchId)->count() + 1),
                sourceReference: $asOf,
            ));
            $this->auditLogger->record('opening_balances_imported', 'accounting', $entry, newValues: ['branch_id' => $branchId, 'as_of' => $asOf, 'lines' => $summary['lines']]);

            return ['journal_entry' => $entry->entry_number] + $summary;
        });
    }
}
