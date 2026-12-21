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
 * A customer has one opening balance, so re-running an import never doubles it. While
 * "erp.customer_opening_balance_editable" is on, it can be corrected once: posted journals are
 * never changed, the difference is posted as one more journal and customer-ledger row, so the
 * customer ledger and the receivables control account stay equal.
 *
 * Receipts pay the opening balance (customer_receipts.opening_allocated_amount). What is still
 * open is the opening balance less those payments; it reaches zero when fully paid. Reports
 * show it as one record per customer.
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

    /**
     * Posts the opening balance, or corrects the existing one to the given amount while editing is
     * allowed. Zero cancels an existing balance.
     *
     * @param  string  $amount  signed, as for post()
     * @return array{type: 'debit'|'credit', document_number: string, amount: string}
     */
    public function set(Customer $customer, string $amount, string $date): array
    {
        return DB::transaction(function () use ($customer, $amount, $date): array {
            /** @var Customer $locked */
            $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $current = $this->find((int) $locked->id);
            if ($current === null || ! $this->isEditable()) {
                return $this->post($locked, $amount, $date);
            }

            $value = Decimal::money($amount);
            if ($value->isEqualTo($current['amount'])) {
                return ['type' => $value->isNegative() ? 'credit' : 'debit', 'document_number' => $current['document_number'], 'amount' => (string) $value->abs()];
            }
            if ($this->entries((int) $locked->id)->count() > 1) {
                throw new BusinessRuleException('OPENING_BALANCE_ALREADY_CORRECTED', "The opening balance of customer {$locked->code} was already corrected once and cannot be changed again.", status: 409);
            }
            $paid = Decimal::money($current['paid']);
            if ($paid->isPositive() && $value->isLessThan($paid)) {
                throw new BusinessRuleException('OPENING_BALANCE_BELOW_PAID', "Customer {$locked->code} has already paid {$paid} of the opening balance, so it cannot be set below that.", status: 422);
            }
            $difference = $value->minus(Decimal::money($current['amount']));
            if (! $difference->isZero()) {
                $adjustment = $this->entries((int) $locked->id)->count();
                $this->postBalance($locked, $difference->abs(), $difference->isPositive(), $date, "adjustment-{$adjustment}");
                $this->auditLogger->record('customer_opening_balance_changed', 'collections', $locked,
                    ['amount' => $current['amount']], ['amount' => (string) $value, 'date' => $date]);
            }

            return [
                'type' => $value->isNegative() ? 'credit' : 'debit',
                'document_number' => $current['document_number'],
                'amount' => (string) $value->abs(),
            ];
        });
    }

    public function isEditable(): bool
    {
        return (bool) config('erp.customer_opening_balance_editable');
    }

    /**
     * What posted receipts have paid of the customer's opening balance.
     */
    public function paid(int $customerId): string
    {
        $paid = DB::table('customer_receipts')
            ->where('customer_id', $customerId)
            ->where('status', 'posted')
            ->sum('opening_allocated_amount');

        return (string) Decimal::money($paid);
    }

    /**
     * What is still owed of the opening balance: zero for a credit balance or once fully paid.
     */
    public function outstanding(int $customerId): string
    {
        return $this->find($customerId)['outstanding'] ?? '0.00';
    }

    public function hasOpeningBalance(int $customerId): bool
    {
        return $this->entries($customerId)->exists();
    }

    /**
     * The amount is signed and includes every correction; date and number are those of the first
     * entry. "paid" is what receipts settled, "outstanding" what is still open (never negative).
     *
     * @return array{amount: string, paid: string, outstanding: string, date: string, document_number: string, editable: bool}|null
     */
    public function find(int $customerId): ?array
    {
        $entries = $this->entries($customerId)->orderBy('id')->get(['entry_date', 'document_number', 'debit', 'credit']);
        $first = $entries->first();
        if ($first === null) {
            return null;
        }

        $amount = $entries->reduce(
            fn (BigDecimal $total, object $entry): BigDecimal => $total->plus(Decimal::money($entry->debit))->minus(Decimal::money($entry->credit)),
            BigDecimal::zero(),
        );

        $paid = Decimal::money($this->paid($customerId));
        $open = $amount->minus($paid);

        return [
            'amount' => (string) Decimal::money($amount),
            'paid' => (string) $paid,
            'outstanding' => (string) Decimal::money($open->isPositive() ? $open : BigDecimal::zero()),
            'date' => substr((string) $first->entry_date, 0, 10),
            'document_number' => $first->document_number,
            'editable' => $this->isEditable() && $entries->count() === 1,
        ];
    }

    private function entries(int $customerId): Builder
    {
        return DB::table('customer_ledger_entries')->where('customer_id', $customerId)->where('document_type', self::DOCUMENT_TYPE);
    }

    /**
     * @return array{type: 'debit'|'credit', document_number: string, amount: string}
     */
    private function postBalance(Customer $customer, BigDecimal $amount, bool $debit, string $date, string $sourceEvent = 'posting'): array
    {
        $label = match (true) {
            $sourceEvent !== 'posting' => 'Opening balance adjustment ',
            $debit => 'Opening balance ',
            default => 'Opening credit balance ',
        };
        $narration = $label.$customer->code;
        $journal = $this->journals->post($this->journal($customer, $date, $narration, $amount, $debit, $sourceEvent));

        $this->ledger->record(
            (int) $customer->id, $date, self::DOCUMENT_TYPE, (int) $journal->id, $journal->entry_number,
            $debit ? $amount : BigDecimal::zero(), $debit ? BigDecimal::zero() : $amount, (int) $journal->id,
            $customer->default_sales_representative_id !== null ? (int) $customer->default_sales_representative_id : null,
            $narration,
        );

        return ['type' => $debit ? 'debit' : 'credit', 'document_number' => $journal->entry_number, 'amount' => (string) $amount];
    }

    private function journal(Customer $customer, string $date, string $narration, BigDecimal $amount, bool $debit, string $sourceEvent): JournalEntryData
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
            sourceEvent: $sourceEvent,
            sourceReference: $customer->code,
        );
    }
}
