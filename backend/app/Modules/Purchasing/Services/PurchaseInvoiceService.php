<?php

namespace App\Modules\Purchasing\Services;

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
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\GoodsReceivedNoteItem;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Suppliers\Models\Supplier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Supplier invoices matched to posted GRN lines. The single writer for purchase invoices.
 *
 * Lines are priced at the GRN cost, so the invoice clears goods received not invoiced
 * exactly; a supplier price difference is corrected on the supplier side, not here.
 * Supplier tax is not recorded in this release (tax_total stays zero).
 *
 *  - Posting:   Dr Goods received not invoiced   Cr Accounts payable   (+ supplier ledger credit)
 *  - Reversal:  reverses the journal and releases the GRN quantities. Refused while any
 *               payment or credit is allocated to the invoice.
 */
class PurchaseInvoiceService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly SupplierLedgerService $supplierLedger,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{supplier_id: int, supplier_invoice_number: string, invoice_date: string, due_date?: string|null, notes?: string|null, items: array<array-key, array{goods_received_note_item_id: int, quantity: string}>}  $data
     */
    public function createDraft(array $data): PurchaseInvoice
    {
        return DB::transaction(function () use ($data): PurchaseInvoice {
            $supplier = Supplier::query()->findOrFail($data['supplier_id']);
            if ($supplier->status !== 'active') {
                throw new BusinessRuleException('SUPPLIER_NOT_ACTIVE', "Supplier {$supplier->code} is not active.");
            }
            if (PurchaseInvoice::query()->where('supplier_id', $supplier->id)->where('supplier_invoice_number', $data['supplier_invoice_number'])->exists()) {
                throw new BusinessRuleException('SUPPLIER_INVOICE_DUPLICATE', "Supplier invoice {$data['supplier_invoice_number']} is already recorded for {$supplier->name}.", status: 409);
            }

            $items = GoodsReceivedNoteItem::query()
                ->whereIn('id', array_column($data['items'], 'goods_received_note_item_id'))
                ->orderBy('id')->get()->keyBy('id');
            $notes = GoodsReceivedNote::query()->whereIn('id', $items->pluck('goods_received_note_id')->unique())->get()->keyBy('id');

            $branchIds = $notes->pluck('branch_id')->unique();
            if ($branchIds->count() !== 1) {
                throw new BusinessRuleException('INVOICE_MIXED_BRANCHES', 'All invoiced GRN lines must belong to one branch.');
            }

            $lines = [];
            $subtotal = BigDecimal::zero();
            foreach (array_values($data['items']) as $index => $request) {
                $item = $items->get($request['goods_received_note_item_id']) ?? throw new BusinessRuleException('GRN_LINE_NOT_FOUND', 'A GRN line was not found.');
                $grn = $notes->get($item->goods_received_note_id);
                $this->guardMatchable($grn, $item, $supplier);

                $quantity = Decimal::quantity($request['quantity']);
                if (! $quantity->isPositive()) {
                    throw new BusinessRuleException('INVOICE_QUANTITY_INVALID', 'Invoice quantities must be greater than zero.');
                }
                $baseQuantity = Decimal::quantity($quantity->multipliedBy($item->conversion_factor));
                $remaining = $this->remaining($item);
                if ($baseQuantity->isGreaterThan($remaining)) {
                    throw new BusinessRuleException('INVOICE_EXCEEDS_RECEIVED', "GRN {$grn->grn_number} line {$item->line_number} has only {$remaining} left to invoice.");
                }

                $lineTotal = Decimal::money(Decimal::of($item->total_cost)->multipliedBy($baseQuantity)->dividedBy($item->base_quantity, 6, RoundingMode::HalfUp));
                $subtotal = $subtotal->plus($lineTotal);
                $lines[] = [
                    'line_number' => $index + 1,
                    'goods_received_note_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id,
                    'quantity' => (string) $quantity,
                    'conversion_factor' => $item->conversion_factor,
                    'base_quantity' => (string) $baseQuantity,
                    'unit_price' => (string) $item->unit_cost,
                    'net_amount' => (string) $lineTotal,
                    'line_total' => (string) $lineTotal,
                ];
            }

            $branchId = (int) $branchIds->first();
            $invoice = PurchaseInvoice::query()->create([
                'invoice_number' => $this->numbers->next('purchase_invoice', $data['invoice_date'], $branchId),
                'supplier_invoice_number' => $data['supplier_invoice_number'],
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? date('Y-m-d', strtotime($data['invoice_date'].' +'.(int) $supplier->credit_days.' days')),
                'currency_code' => config('erp.base_currency'),
                'subtotal' => (string) $subtotal,
                'grand_total' => (string) $subtotal,
                'balance_due' => '0',
                'status' => DocumentStatus::Draft,
                'payment_status' => PaymentStatus::Unpaid,
                'notes' => $data['notes'] ?? null,
            ]);
            $invoice->items()->createMany($lines);

            $this->auditLogger->record('purchase_invoice_created', 'purchasing', $invoice, newValues: [
                'number' => $invoice->invoice_number, 'supplier_invoice' => $invoice->supplier_invoice_number, 'total' => (string) $subtotal,
            ]);

            return $invoice;
        });
    }

    public function post(PurchaseInvoice $invoice): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice): PurchaseInvoice {
            $locked = $this->lockInStatus($invoice, DocumentStatus::Draft, 'DOCUMENT_NOT_DRAFT');
            $locked->load('items');
            if ($locked->items->isEmpty()) {
                throw new BusinessRuleException('DOCUMENT_EMPTY', 'The invoice has no lines.');
            }

            $grnItems = GoodsReceivedNoteItem::query()->whereIn('id', $locked->items->pluck('goods_received_note_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $notes = GoodsReceivedNote::query()->whereIn('id', $grnItems->pluck('goods_received_note_id')->unique())->get()->keyBy('id');
            $supplier = Supplier::query()->findOrFail($locked->supplier_id);

            foreach ($locked->items as $line) {
                $item = $grnItems->get($line->goods_received_note_item_id);
                $this->guardMatchable($notes->get($item->goods_received_note_id), $item, $supplier);
                if (Decimal::of($line->base_quantity)->isGreaterThan($this->remaining($item))) {
                    throw new BusinessRuleException('INVOICE_EXCEEDS_RECEIVED', "GRN line {$item->line_number} no longer has {$line->base_quantity} left to invoice.");
                }
                $item->forceFill(['invoiced_base_quantity' => (string) Decimal::quantity(Decimal::of($item->invoiced_base_quantity)->plus($line->base_quantity))])->save();
            }

            $total = Decimal::money(Decimal::sum($locked->items->pluck('line_total')));
            $dims = ['supplier_id' => (int) $locked->supplier_id];
            $narration = "Purchase invoice {$locked->invoice_number} ({$locked->supplier_invoice_number})";

            $journal = $this->journals->post(new JournalEntryData(
                branchId: (int) $locked->branch_id,
                entryDate: $locked->invoice_date->toDateString(),
                source: JournalSource::PurchaseInvoice,
                narration: $narration,
                lines: [
                    JournalLineData::debit($this->accounts->idFor(AccountMappingKey::GoodsReceivedNotInvoiced), $total, $narration, $dims),
                    JournalLineData::credit($this->accounts->idFor(AccountMappingKey::AccountsPayable), $total, $narration, $dims),
                ],
                sourceType: PurchaseInvoice::SOURCE_TYPE,
                sourceId: (int) $locked->id,
                sourceEvent: 'posting',
                sourceReference: $locked->invoice_number,
            ));

            $this->supplierLedger->record(
                (int) $locked->supplier_id, $locked->invoice_date->toDateString(), PurchaseInvoice::SOURCE_TYPE,
                (int) $locked->id, $locked->invoice_number, BigDecimal::zero(), $total, (int) $journal->id, $narration,
            );

            $locked->forceFill([
                'subtotal' => (string) $total,
                'grand_total' => (string) $total,
                'balance_due' => (string) $total,
                'status' => DocumentStatus::Posted,
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ])->save();

            $this->auditLogger->record('purchase_invoice_posted', 'purchasing', $locked, newValues: [
                'number' => $locked->invoice_number, 'total' => (string) $total, 'journal_entry' => $journal->entry_number,
            ]);

            return $locked;
        });
    }

    public function cancelDraft(PurchaseInvoice $invoice, string $reason): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice, $reason): PurchaseInvoice {
            $locked = $this->lockInStatus($invoice, DocumentStatus::Draft, 'DOCUMENT_NOT_DRAFT');
            $locked->forceFill(['status' => DocumentStatus::Cancelled])->save();
            $this->auditLogger->record('purchase_invoice_cancelled', 'purchasing', $locked, ['status' => 'draft'], ['status' => 'cancelled'], $reason);

            return $locked;
        });
    }

    public function reverse(PurchaseInvoice $invoice, string $reason): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice, $reason): PurchaseInvoice {
            $locked = $this->lockInStatus($invoice, DocumentStatus::Posted, 'DOCUMENT_NOT_POSTED');
            if (Decimal::of($locked->amount_paid)->isPositive() || Decimal::of($locked->amount_credited)->isPositive()) {
                throw new BusinessRuleException('INVOICE_HAS_ALLOCATIONS', "Invoice {$locked->invoice_number} has payments or credits allocated. Reverse those first.", status: 409);
            }

            $original = $this->journals->findBySource(PurchaseInvoice::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this invoice was not found.');
            $reversal = $this->journals->reverse($original, "Purchase invoice {$locked->invoice_number} reversed: {$reason}");

            $locked->load('items');
            $grnItems = GoodsReceivedNoteItem::query()->whereIn('id', $locked->items->pluck('goods_received_note_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($locked->items as $line) {
                $item = $grnItems->get($line->goods_received_note_item_id);
                $item->forceFill(['invoiced_base_quantity' => (string) Decimal::quantity(Decimal::of($item->invoiced_base_quantity)->minus($line->base_quantity))])->save();
            }

            $this->supplierLedger->record(
                (int) $locked->supplier_id, $reversal->entry_date->toDateString(), PurchaseInvoice::SOURCE_TYPE,
                (int) $locked->id, $locked->invoice_number, $locked->grand_total, BigDecimal::zero(), (int) $reversal->id,
                "Reversal of purchase invoice {$locked->invoice_number}",
            );

            $locked->forceFill([
                'status' => DocumentStatus::Reversed,
                'balance_due' => '0',
                'reversed_at' => now(),
                'reversed_by' => Auth::id(),
                'reversal_reason' => mb_substr($reason, 0, 500),
            ])->save();
            $this->auditLogger->record('purchase_invoice_reversed', 'purchasing', $locked, ['status' => 'posted'], ['status' => 'reversed'], $reason);

            return $locked;
        });
    }

    /** Quantity of a GRN line (base units) still waiting for a supplier invoice. */
    public function remaining(GoodsReceivedNoteItem $item): BigDecimal
    {
        $left = Decimal::of($item->base_quantity)->minus($item->rejected_base_quantity)->minus($item->invoiced_base_quantity);

        return $left->isNegative() ? BigDecimal::zero() : Decimal::quantity($left);
    }

    private function guardMatchable(GoodsReceivedNote $grn, GoodsReceivedNoteItem $item, Supplier $supplier): void
    {
        if ($grn->status !== StockDocumentStatus::Posted) {
            throw new BusinessRuleException('GRN_NOT_POSTED', "GRN {$grn->grn_number} is not posted, so it cannot be invoiced.");
        }
        if ((int) $grn->supplier_id !== (int) $supplier->id) {
            throw new BusinessRuleException('GRN_SUPPLIER_MISMATCH', "GRN {$grn->grn_number} was received from a different supplier.");
        }
    }

    private function lockInStatus(PurchaseInvoice $invoice, DocumentStatus $expected, string $code): PurchaseInvoice
    {
        /** @var PurchaseInvoice $locked */
        $locked = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
        if ($locked->status !== $expected) {
            throw new BusinessRuleException($code, "Purchase invoice {$locked->invoice_number} is {$locked->status->value}.", status: 409);
        }

        return $locked;
    }
}
