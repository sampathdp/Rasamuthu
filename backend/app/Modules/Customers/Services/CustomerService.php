<?php

namespace App\Modules\Customers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Collections\Models\CustomerLedgerEntry;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerContact;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Representatives\Services\SalesRouteService;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for customers, their contacts and addresses.
 *
 * Credit terms (is_credit_allowed, credit_limit, credit_days, payment_term_id) are changed
 * only through updateCredit(), which needs its own permission. A new customer starts with the
 * table defaults: no credit, limit 0, 0 days. No credit terms are assumed.
 *
 * Invoices and receipts reference the customer row and keep their own amounts, dates and due
 * dates, so nothing here modifies a historical document.
 */
class CustomerService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CustomerLedgerService $ledger,
        private readonly SalesRouteService $routes,
        private readonly DocumentNumberService $numbers,
        private readonly CustomerOpeningBalanceService $openingBalances,
    ) {}

    /**
     * An empty or missing "code" is replaced by the next customer code (CUS-00001, ...).
     *
     * @param  array<string, mixed>  $data  customer columns plus optional "contacts" and "addresses"
     */
    public function create(array $data): Customer
    {
        return DB::transaction(function () use ($data): Customer {
            [$contacts, $addresses] = [$data['contacts'] ?? null, $data['addresses'] ?? null];
            unset($data['contacts'], $data['addresses']);

            if (! is_string($data['code'] ?? null) || trim($data['code']) === '') {
                $data['code'] = $this->numbers->nextMasterCode('customer',
                    fn (string $code): bool => DB::table('customers')->where('code', $code)->exists());
            }

            $customer = Customer::query()->create($data + ['status' => MasterDataStatus::Active->value])->refresh();
            $this->replaceChildren($customer, $contacts, $addresses);
            $this->routes->syncCustomerRoute($customer, null, $customer->sales_route_id !== null ? (int) $customer->sales_route_id : null);

            $this->auditLogger->record('customer_created', 'master_data', $customer, newValues: $customer->only(array_keys($data))
                + array_filter(['contacts' => $contacts, 'addresses' => $addresses], fn ($value) => $value !== null));

            return $customer;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Customer $customer, array $data): Customer
    {
        return DB::transaction(function () use ($customer, $data): Customer {
            [$contacts, $addresses] = [$data['contacts'] ?? null, $data['addresses'] ?? null];
            unset($data['contacts'], $data['addresses']);

            $previousRouteId = $customer->sales_route_id !== null ? (int) $customer->sales_route_id : null;
            $customer->fill($data);
            if ($customer->isDirty()) {
                $this->auditLogger->recordModelChanges('customer_updated', 'master_data', $customer);
                $customer->save();
            }
            $newRouteId = $customer->sales_route_id !== null ? (int) $customer->sales_route_id : null;
            $this->routes->syncCustomerRoute($customer, $previousRouteId, $newRouteId);

            if ($contacts !== null || $addresses !== null) {
                $before = $this->childSnapshot($customer, $contacts !== null, $addresses !== null);
                $this->replaceChildren($customer, $contacts, $addresses);
                $after = $this->childSnapshot($customer, $contacts !== null, $addresses !== null);
                if ($before !== $after) {
                    $this->auditLogger->record('customer_contacts_changed', 'master_data', $customer, $before, $after);
                }
            }

            return $customer;
        });
    }

    /**
     * Changes credit terms under the same row lock SalesInvoiceService takes for its credit
     * check, so a limit change and a credit sale never interleave.
     *
     * @param  array{is_credit_allowed: bool, credit_limit?: string|null, credit_days?: int|null, payment_term_id?: int|null}  $data
     */
    public function updateCredit(Customer $customer, array $data): Customer
    {
        return DB::transaction(function () use ($customer, $data): Customer {
            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $locked->fill(array_filter($data, fn ($value, string $key) => $value !== null || $key === 'payment_term_id', ARRAY_FILTER_USE_BOTH));

            if ($locked->payment_term_id !== null && ! $locked->is_credit_allowed
                && PaymentTerm::query()->whereKey($locked->payment_term_id)->value('is_credit')) {
                throw new BusinessRuleException('PAYMENT_TERM_REQUIRES_CREDIT', 'A credit payment term cannot be assigned to a customer who is not allowed credit.');
            }

            if ($locked->isDirty()) {
                $this->auditLogger->recordModelChanges('customer_credit_changed', 'master_data', $locked);
                $locked->save();
            }

            return $locked;
        });
    }

    public function setStatus(Customer $customer, MasterDataStatus $status): Customer
    {
        return DB::transaction(function () use ($customer, $status): Customer {
            if ($customer->status === $status->value) {
                return $customer;
            }
            $customer->status = $status->value;
            $this->auditLogger->recordModelChanges($status === MasterDataStatus::Active ? 'customer_activated' : 'customer_deactivated', 'master_data', $customer);
            $customer->save();

            return $customer;
        });
    }

    /**
     * Read-only references to the customer's transactions, from the sales and AR ledgers.
     *
     * @return array<string, mixed>
     */
    public function transactionSummary(Customer $customer): array
    {
        $invoices = DB::table('sales_invoices')->where('customer_id', $customer->id);
        $receipts = DB::table('customer_receipts')->where('customer_id', $customer->id);
        $lastInvoice = (clone $invoices)->orderByDesc('invoice_date')->orderByDesc('id')->first(['ulid', 'invoice_number', 'invoice_date', 'status', 'grand_total', 'balance_due']);
        $lastReceipt = (clone $receipts)->orderByDesc('receipt_date')->orderByDesc('id')->first(['ulid', 'receipt_number', 'receipt_date', 'status', 'total_amount']);

        return [
            'outstanding_balance' => $this->ledger->balance((int) $customer->id),
            'opening_balance' => $this->openingBalances->find((int) $customer->id),
            'invoice_count' => (clone $invoices)->count(),
            'open_invoice_count' => (clone $invoices)->where('status', 'posted')->where('balance_due', '>', 0)->count(),
            'receipt_count' => (clone $receipts)->count(),
            'last_invoice' => $lastInvoice === null ? null : [
                'id' => $lastInvoice->ulid,
                'invoice_number' => $lastInvoice->invoice_number,
                'invoice_date' => $lastInvoice->invoice_date,
                'status' => $lastInvoice->status,
                'grand_total' => (string) $lastInvoice->grand_total,
                'balance_due' => (string) $lastInvoice->balance_due,
            ],
            'last_receipt' => $lastReceipt === null ? null : [
                'id' => $lastReceipt->ulid,
                'receipt_number' => $lastReceipt->receipt_number,
                'receipt_date' => $lastReceipt->receipt_date,
                'status' => $lastReceipt->status,
                'total_amount' => (string) $lastReceipt->total_amount,
            ],
        ];
    }

    /**
     * The customer's account for a period, from the customer ledger: the balance brought
     * forward, every entry with a running balance, and the closing balance. Positive balances
     * are amounts the customer owes.
     *
     * @param  string|null  $dateFrom  null to start at the first entry
     * @param  string|null  $dateTo  null to end at the last entry
     * @return array<string, mixed>
     */
    public function statement(Customer $customer, ?string $dateFrom, ?string $dateTo): array
    {
        $opening = Decimal::of($dateFrom === null ? 0 : $this->ledger->balance((int) $customer->id, date('Y-m-d', strtotime($dateFrom.' -1 day'))));
        $running = $opening;
        $debits = $credits = Decimal::of(0);

        $entries = CustomerLedgerEntry::query()->where('customer_id', $customer->id)
            ->when($dateFrom !== null, fn ($query) => $query->where('entry_date', '>=', $dateFrom))
            ->when($dateTo !== null, fn ($query) => $query->where('entry_date', '<=', $dateTo))
            ->orderBy('entry_date')->orderBy('id')->get()
            ->map(function (CustomerLedgerEntry $entry) use (&$running, &$debits, &$credits): array {
                $running = $running->plus($entry->debit)->minus($entry->credit);
                $debits = $debits->plus($entry->debit);
                $credits = $credits->plus($entry->credit);

                return [
                    'id' => (int) $entry->id,
                    'date' => $entry->entry_date->toDateString(),
                    'document_type' => $entry->document_type,
                    'document_number' => $entry->document_number,
                    'description' => $entry->description,
                    'debit' => (string) $entry->debit,
                    'credit' => (string) $entry->credit,
                    'balance' => (string) Decimal::money($running),
                ];
            });

        return [
            'customer' => PublicReference::of($customer),
            'date_from' => $dateFrom ?? $entries->first()['date'] ?? $dateTo ?? now()->toDateString(),
            'date_to' => $dateTo ?? $entries->last()['date'] ?? now()->toDateString(),
            'opening_balance' => (string) Decimal::money($opening),
            'total_debits' => (string) Decimal::money($debits),
            'total_credits' => (string) Decimal::money($credits),
            'closing_balance' => (string) Decimal::money($running),
            'entries' => $entries->values()->all(),
        ];
    }

    /**
     * The same figure as the customer outstanding report: the net ledger balance, so customers in
     * credit reduce it, and a deleted customer counts while money is still open.
     *
     * @param  int|null  $salesRepresentativeId  null for every customer; 0 matches none
     * @return array{outstanding_balance: string, customer_count: int}
     */
    public function outstandingSummary(?int $salesRepresentativeId): array
    {
        $balances = DB::table('customer_ledger_entries as e')
            ->join('customers as c', 'c.id', '=', 'e.customer_id')
            ->when($salesRepresentativeId !== null, fn ($q) => $q->where('c.default_sales_representative_id', $salesRepresentativeId))
            ->groupBy('e.customer_id')
            ->selectRaw('SUM(e.debit - e.credit) AS balance');

        $row = DB::query()->fromSub($balances, 'b')
            ->selectRaw('COALESCE(SUM(b.balance), 0) AS total, COUNT(CASE WHEN b.balance > 0 THEN 1 END) AS owing')
            ->first();

        return [
            'outstanding_balance' => (string) Decimal::money($row->total ?? 0),
            'customer_count' => (int) ($row->owing ?? 0),
        ];
    }

    /**
     * Replaces contacts and/or addresses (null = leave unchanged). Nothing references these
     * rows, so replacing them cannot affect documents.
     *
     * @param  list<array<string, mixed>>|null  $contacts
     * @param  list<array<string, mixed>>|null  $addresses
     */
    private function replaceChildren(Customer $customer, ?array $contacts, ?array $addresses): void
    {
        if ($contacts !== null) {
            if (count(array_filter($contacts, fn (array $contact): bool => (bool) ($contact['is_primary'] ?? false))) > 1) {
                throw new BusinessRuleException('PRIMARY_CONTACT_DUPLICATED', 'Only one contact can be primary.');
            }
            CustomerContact::query()->where('customer_id', $customer->id)->delete();
            foreach ($contacts as $contact) {
                $customer->contacts()->create($contact);
            }
        }

        if ($addresses !== null) {
            foreach (CustomerAddress::TYPES as $type) {
                $defaults = array_filter($addresses, fn (array $address): bool => $address['address_type'] === $type && (bool) ($address['is_default'] ?? false));
                if (count($defaults) > 1) {
                    throw new BusinessRuleException('DEFAULT_ADDRESS_DUPLICATED', "Only one {$type} address can be the default.");
                }
            }
            CustomerAddress::query()->where('customer_id', $customer->id)->delete();
            foreach ($addresses as $address) {
                $customer->addresses()->create($address);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function childSnapshot(Customer $customer, bool $contacts, bool $addresses): array
    {
        $hidden = ['id', 'customer_id', 'created_at', 'updated_at'];

        return array_filter([
            'contacts' => $contacts ? $customer->contacts()->orderBy('id')->get()->map(fn ($row) => $row->makeHidden($hidden)->toArray())->all() : null,
            'addresses' => $addresses ? $customer->addresses()->orderBy('id')->get()->map(fn ($row) => $row->makeHidden($hidden)->toArray())->all() : null,
        ], fn ($value) => $value !== null);
    }
}
