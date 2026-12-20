<?php

namespace App\Modules\Collections\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Brings a customer's outstanding balance from the previous system into the ledgers at go-live.
 *
 * No sales invoice is created: an opening balance is a journal plus one customer-ledger row, so it
 * counts toward the customer's outstanding balance and credit exposure without appearing as an
 * invoice anywhere.
 *   Debit balance (customer owes us):  Dr Accounts receivable   Cr Opening balance equity
 *   Credit balance (we owe customer):  Dr Opening balance equity   Cr Accounts receivable
 *
 * A customer gets at most one opening balance, so re-running an import never doubles it.
 */
class CustomerOpeningBalanceService
{
    public const DOCUMENT_TYPE = 'customer_opening_balance';

    public function __construct(
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly CustomerLedgerService $ledger,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  string  $amount  positive for a debit balance (receivable), negative for a credit balance
     * @return array{type: 'debit'|'credit', document_number: string, amount: string}
     */
    public function post(Customer $customer, string $amount, string $date): array
    {
        $value = Decimal::money($amount);
        if ($value->isZero()) {
            throw new BusinessRuleException('OPENING_BALANCE_ZERO', "The opening balance of customer {$customer->code} is zero.");
        }

        return DB::transaction(function () use ($customer, $value, $date): array {
            /** @var Customer $locked */
            $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            if ($this->hasOpeningBalance((int) $locked->id)) {
                throw new BusinessRuleException('OPENING_BALANCE_EXISTS', "Customer {$locked->code} already has an opening balance.", status: 409);
            }

            $result = $this->postBalance($locked, $value->abs(), $value->isPositive(), $date);

            $this->auditLogger->record('customer_opening_balance_posted', 'collections', $locked, newValues: $result + ['date' => $date]);

            return $result;
        });
    }

    public function hasOpeningBalance(int $customerId): bool
    {
        return $this->entries($customerId)->exists();
    }

    /**
     * @return array{amount: string, date: string, document_number: string}|null  amount is signed
     */
    public function find(int $customerId): ?array
    {
        $entry = $this->entries($customerId)->first(['entry_date', 'document_number', 'debit', 'credit']);

        return $entry === null ? null : [
            'amount' => (string) Decimal::money($entry->debit)->minus(Decimal::money($entry->credit)),
            'date' => substr((string) $entry->entry_date, 0, 10),
            'document_number' => $entry->document_number,
        ];
    }

    private function entries(int $customerId): Builder
    {
        return DB::table('customer_ledger_entries')->where('customer_id', $customerId)->where('document_type', self::DOCUMENT_TYPE);
    }

    /**
     * @return array{type: 'debit'|'credit', document_number: string, amount: string}
     */
    private function postBalance(Customer $customer, BigDecimal $amount, bool $debit, string $date): array
    {
        $narration = ($debit ? 'Opening balance ' : 'Opening credit balance ').$customer->code;
        $journal = $this->journals->post($this->journal($customer, $date, $narration, $amount, $debit));

        $this->ledger->record(
            (int) $customer->id, $date, self::DOCUMENT_TYPE, (int) $journal->id, $journal->entry_number,
            $debit ? $amount : BigDecimal::zero(), $debit ? BigDecimal::zero() : $amount, (int) $journal->id,
            $customer->default_sales_representative_id !== null ? (int) $customer->default_sales_representative_id : null,
            $narration,
        );

        return ['type' => $debit ? 'debit' : 'credit', 'document_number' => $journal->entry_number, 'amount' => (string) $amount];
    }

    private function journal(Customer $customer, string $date, string $narration, BigDecimal $amount, bool $debit): JournalEntryData
    {
        $dims = ['customer_id' => (int) $customer->id];
        $receivables = $this->accounts->idFor(AccountMappingKey::AccountsReceivable);
        $equity = $this->accounts->idFor(AccountMappingKey::OpeningBalanceEquity);

        return new JournalEntryData(
            branchId: (int) $customer->branch_id,
            entryDate: $date,
            source: JournalSource::OpeningBalance,
            narration: $narration,
            lines: $debit
                ? [JournalLineData::debit($receivables, $amount, $narration, $dims), JournalLineData::credit($equity, $amount, $narration)]
                : [JournalLineData::debit($equity, $amount, $narration), JournalLineData::credit($receivables, $amount, $narration, $dims)],
            sourceType: self::DOCUMENT_TYPE,
            sourceId: (int) $customer->id,
            sourceEvent: 'posting',
            sourceReference: $customer->code,
        );
    }
}
