<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Core\Support\Decimal;
use App\Modules\Purchasing\Models\SupplierLedgerEntry;
use Brick\Math\BigDecimal;

/**
 * Writes the supplier sub-ledger. Called by posting services inside their transaction,
 * always alongside the journal that hits the Accounts Payable control account.
 */
class SupplierLedgerService
{
    public function record(
        int $supplierId,
        string $entryDate,
        string $documentType,
        int $documentId,
        string $documentNumber,
        BigDecimal|string $debit,
        BigDecimal|string $credit,
        int $journalEntryId,
        ?string $description = null,
    ): SupplierLedgerEntry {
        return SupplierLedgerEntry::query()->create([
            'supplier_id' => $supplierId,
            'entry_date' => $entryDate,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'document_number' => $documentNumber,
            'debit' => (string) Decimal::money($debit),
            'credit' => (string) Decimal::money($credit),
            'journal_entry_id' => $journalEntryId,
            'description' => $description,
        ]);
    }

    /** Amount owed to the supplier (credits minus debits). Negative means the supplier owes us. */
    public function balance(int $supplierId, ?string $asOf = null): string
    {
        $net = SupplierLedgerEntry::query()
            ->where('supplier_id', $supplierId)
            ->when($asOf !== null, fn ($query) => $query->where('entry_date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(credit - debit), 0) AS balance')
            ->value('balance');

        return (string) Decimal::money($net);
    }
}
