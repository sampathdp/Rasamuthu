<?php

namespace App\Modules\Collections\Services;

use App\Modules\Collections\Models\CustomerLedgerEntry;
use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;

/**
 * Writes the customer sub-ledger. Called by posting services inside their transaction,
 * always alongside the journal that hits the Accounts Receivable control account.
 */
class CustomerLedgerService
{
    public function record(
        int $customerId,
        string $entryDate,
        string $documentType,
        int $documentId,
        string $documentNumber,
        BigDecimal|string $debit,
        BigDecimal|string $credit,
        int $journalEntryId,
        ?int $salesRepresentativeId = null,
        ?string $description = null,
    ): CustomerLedgerEntry {
        return CustomerLedgerEntry::query()->create([
            'customer_id' => $customerId,
            'entry_date' => $entryDate,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'document_number' => $documentNumber,
            'debit' => (string) Decimal::money($debit),
            'credit' => (string) Decimal::money($credit),
            'journal_entry_id' => $journalEntryId,
            'sales_representative_id' => $salesRepresentativeId,
            'description' => $description,
        ]);
    }

    public function balance(int $customerId, ?string $asOf = null): string
    {
        $net = CustomerLedgerEntry::query()
            ->where('customer_id', $customerId)
            ->when($asOf !== null, fn ($query) => $query->where('entry_date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) AS balance')
            ->value('balance');

        return (string) Decimal::money($net);
    }
}
