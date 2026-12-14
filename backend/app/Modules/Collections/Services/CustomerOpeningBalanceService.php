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
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Enums\SaleType;
use App\Modules\Sales\Models\SalesInvoice;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Brings a customer's outstanding balance from the previous system into the ledgers at go-live.
 *
 * A debit balance (the customer owes us) becomes a posted sales invoice of type
 * "opening_balance" with no lines, so receipts allocate against it like any other invoice and
 * reversing it uses the normal invoice reversal:
 *   Dr Accounts receivable   Cr Opening balance equity
 *
 * A credit balance (we owe the customer) has no document to allocate against; it is posted as
 * a journal and a customer-ledger credit:
 *   Dr Opening balance equity   Cr Accounts receivable
 *
 * A customer gets at most one opening balance, so re-running an import never doubles it.
 */
class CustomerOpeningBalanceService
{
    public const INVOICE_TYPE = 'opening_balance';

    public const CREDIT_DOCUMENT_TYPE = 'customer_opening_balance';

    public function __construct(
        private readonly DocumentNumberService $numbers,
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

            $result = $value->isPositive()
                ? $this->postDebit($locked, $value, $date)
                : $this->postCredit($locked, $value->abs(), $date);

            $this->auditLogger->record('customer_opening_balance_posted', 'collections', $locked, newValues: $result + ['date' => $date]);

            return $result;
        });
    }

    public function hasOpeningBalance(int $customerId): bool
    {
        return SalesInvoice::query()->where('customer_id', $customerId)->where('invoice_type', self::INVOICE_TYPE)
            ->where('status', '!=', DocumentStatus::Reversed)->exists()
            || DB::table('customer_ledger_entries')->where('customer_id', $customerId)->where('document_type', self::CREDIT_DOCUMENT_TYPE)->exists();
    }

    /**
     * @return array{type: 'debit', document_number: string, amount: string}
     */
    private function postDebit(Customer $customer, BigDecimal $amount, string $date): array
    {
        $total = (string) $amount;
        $invoice = SalesInvoice::query()->create([
            'invoice_number' => $this->numbers->next('customer_opening_balance', $date),
            'invoice_type' => self::INVOICE_TYPE,
            'sale_type' => SaleType::Credit,
            'branch_id' => $customer->branch_id,
            'customer_id' => $customer->id,
            'sales_representative_id' => $customer->default_sales_representative_id,
            'sales_route_id' => $customer->sales_route_id,
            'price_list_id' => $customer->price_list_id,
            'payment_term_id' => $customer->payment_term_id,
            'invoice_date' => $date,
            'due_date' => $date,
            'currency_code' => config('erp.base_currency'),
            'gross_total' => $total,
            'net_total' => $total,
            'grand_total' => $total,
            'balance_due' => $total,
            'status' => DocumentStatus::Posted,
            'payment_status' => PaymentStatus::Unpaid,
            'origin' => 'import',
            'notes' => 'Opening balance brought forward',
            'posted_at' => now(),
            'posted_by' => Auth::id(),
        ]);

        $journal = $this->journals->post($this->journal($customer, $date, "Opening balance {$invoice->invoice_number}", $amount, true,
            SalesInvoice::SOURCE_TYPE, (int) $invoice->id, $invoice->invoice_number));

        $this->ledger->record(
            (int) $customer->id, $date, SalesInvoice::SOURCE_TYPE, (int) $invoice->id, $invoice->invoice_number,
            $amount, BigDecimal::zero(), (int) $journal->id,
            $customer->default_sales_representative_id !== null ? (int) $customer->default_sales_representative_id : null,
            "Opening balance {$invoice->invoice_number}",
        );

        return ['type' => 'debit', 'document_number' => $invoice->invoice_number, 'amount' => $total];
    }

    /**
     * @return array{type: 'credit', document_number: string, amount: string}
     */
    private function postCredit(Customer $customer, BigDecimal $amount, string $date): array
    {
        $journal = $this->journals->post($this->journal($customer, $date, "Opening credit balance {$customer->code}", $amount, false,
            self::CREDIT_DOCUMENT_TYPE, (int) $customer->id, $customer->code));

        $this->ledger->record(
            (int) $customer->id, $date, self::CREDIT_DOCUMENT_TYPE, (int) $journal->id, $journal->entry_number,
            BigDecimal::zero(), $amount, (int) $journal->id,
            $customer->default_sales_representative_id !== null ? (int) $customer->default_sales_representative_id : null,
            'Opening credit balance',
        );

        return ['type' => 'credit', 'document_number' => $journal->entry_number, 'amount' => (string) $amount];
    }

    private function journal(Customer $customer, string $date, string $narration, BigDecimal $amount, bool $receivable, string $sourceType, int $sourceId, string $reference): JournalEntryData
    {
        $dims = ['customer_id' => (int) $customer->id];
        $receivables = $this->accounts->idFor(AccountMappingKey::AccountsReceivable);
        $equity = $this->accounts->idFor(AccountMappingKey::OpeningBalanceEquity);

        return new JournalEntryData(
            branchId: (int) $customer->branch_id,
            entryDate: $date,
            source: JournalSource::OpeningBalance,
            narration: $narration,
            lines: $receivable
                ? [JournalLineData::debit($receivables, $amount, $narration, $dims), JournalLineData::credit($equity, $amount, $narration)]
                : [JournalLineData::debit($equity, $amount, $narration), JournalLineData::credit($receivables, $amount, $narration, $dims)],
            sourceType: $sourceType,
            sourceId: $sourceId,
            sourceEvent: 'posting',
            sourceReference: $reference,
        );
    }
}
