<?php

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Services\InventoryAccountResolver;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Tax\Data\TaxComponent;
use App\Modules\Tax\Services\TaxRecorder;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Customer returns against a posted invoice. A return is created and posted in one step:
 * sellable goods go back into the invoice warehouse at their original cost, damaged or expired
 * goods only credit the customer. The credit is applied to what the invoice still owes; the rest
 * stays as credit on the customer account.
 */
class SalesReturnService
{
    public const CONDITIONS = ['sellable', 'damaged', 'expired'];

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly InventoryLedgerService $inventory,
        private readonly InventoryAccountResolver $inventoryAccounts,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly CustomerLedgerService $customerLedger,
        private readonly TaxRecorder $taxRecorder,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{invoice_id: int, return_date: string, reason?: ?string, origin?: string, client_reference?: ?string, mobile_device_id?: ?int, items: list<array{line_number: int, quantity: string, stock_condition: string}>}  $data
     */
    public function createAndPost(array $data): SalesReturn
    {
        if (! empty($data['client_reference'])) {
            $existing = SalesReturn::query()->where('client_reference', $data['client_reference'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($data): SalesReturn {
            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::query()->with(['items.product', 'items.taxes', 'warehouse'])->lockForUpdate()->findOrFail($data['invoice_id']);
            if ($invoice->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('INVOICE_NOT_POSTED', "Invoice {$invoice->invoice_number} is {$invoice->status->value}; only posted invoices can be returned.", status: 409);
            }
            if ($data['return_date'] < $invoice->invoice_date->toDateString()) {
                throw new BusinessRuleException('RETURN_BEFORE_INVOICE', 'The return date is before the invoice date.');
            }

            $itemsByLine = $invoice->items->keyBy('line_number');
            $lines = [];
            $seen = [];
            foreach ($data['items'] as $input) {
                $lineNumber = (int) $input['line_number'];
                if (isset($seen[$lineNumber])) {
                    throw new BusinessRuleException('DUPLICATE_RETURN_LINE', "Invoice line {$lineNumber} appears twice in the return.");
                }
                $seen[$lineNumber] = true;
                $item = $itemsByLine[$lineNumber] ?? throw new BusinessRuleException('INVOICE_LINE_NOT_FOUND', "Invoice {$invoice->invoice_number} has no line {$lineNumber}.");
                if (! in_array($input['stock_condition'], self::CONDITIONS, true)) {
                    throw new BusinessRuleException('INVALID_STOCK_CONDITION', 'Stock condition must be sellable, damaged or expired.');
                }

                $quantity = Decimal::quantity($input['quantity']);
                if (! $quantity->isPositive()) {
                    throw new BusinessRuleException('INVALID_RETURN_QUANTITY', 'Return quantity must be greater than zero.');
                }
                $baseQuantity = Decimal::quantity($quantity->multipliedBy($item->conversion_factor));
                $returnedBefore = Decimal::of($item->returned_base_quantity);
                $invoiced = Decimal::of($item->base_quantity);
                if ($returnedBefore->plus($baseQuantity)->isGreaterThan($invoiced)) {
                    $left = Decimal::quantity($invoiced->minus($returnedBefore));
                    throw new BusinessRuleException('RETURN_EXCEEDS_INVOICED', "Line {$lineNumber} ({$item->product->code}): only {$left} (base unit) is still returnable.");
                }

                $lines[] = compact('item', 'input', 'quantity', 'baseQuantity', 'returnedBefore', 'invoiced');
            }

            $return = SalesReturn::query()->create([
                'return_number' => $this->numbers->next('sales_return', $data['return_date'], (int) $invoice->branch_id),
                'branch_id' => $invoice->branch_id,
                'customer_id' => $invoice->customer_id,
                'sales_invoice_id' => $invoice->id,
                'sales_representative_id' => $invoice->sales_representative_id,
                'return_date' => $data['return_date'],
                'reason' => $data['reason'] ?? null,
                'status' => DocumentStatus::Draft,
                'net_total' => '0', 'tax_total' => '0', 'grand_total' => '0', 'cost_total' => '0',
                'origin' => $data['origin'] ?? 'web',
                'client_reference' => $data['client_reference'] ?? null,
                'mobile_device_id' => $data['mobile_device_id'] ?? null,
            ]);

            $totals = ['net' => BigDecimal::zero(), 'tax' => BigDecimal::zero(), 'cost' => BigDecimal::zero()];
            $taxByType = [];
            $taxComponents = [];
            $stockMovements = [];

            foreach ($lines as $index => $line) {
                $item = $line['item'];
                // Cumulative share keeps the sum of all partial returns equal to the invoice line.
                $share = fn (string $amount): BigDecimal => Decimal::money($this->portion($amount, $line['returnedBefore']->plus($line['baseQuantity']), $line['invoiced']))
                    ->minus(Decimal::money($this->portion($amount, $line['returnedBefore'], $line['invoiced'])));

                $net = $share((string) $item->net_amount);
                $tax = $share((string) $item->tax_amount);
                $unitCost = Decimal::cost($item->unit_cost);
                $restock = $line['input']['stock_condition'] === 'sellable' && $item->product->is_stock_tracked;
                $cost = $restock ? Decimal::money($unitCost->multipliedBy($line['baseQuantity'])) : BigDecimal::zero();

                $row = $return->items()->create([
                    'line_number' => $index + 1,
                    'sales_invoice_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id,
                    'stock_condition' => $line['input']['stock_condition'],
                    'return_warehouse_id' => $invoice->warehouse_id,
                    'return_location_id' => $item->location_id,
                    'batch_id' => $item->batch_id,
                    'quantity' => (string) $line['quantity'],
                    'conversion_factor' => (string) $item->conversion_factor,
                    'base_quantity' => (string) $line['baseQuantity'],
                    'unit_price' => (string) $item->unit_price,
                    'net_amount' => (string) $net,
                    'tax_amount' => (string) $tax,
                    'line_total' => (string) $net->plus($tax),
                    'unit_cost' => (string) $unitCost,
                ]);

                foreach ($item->taxes as $itemTax) {
                    $taxPart = $this->portionDelta((string) $itemTax->tax_amount, $line['returnedBefore'], $line['baseQuantity'], $line['invoiced']);
                    $taxablePart = $this->portionDelta((string) $itemTax->taxable_amount, $line['returnedBefore'], $line['baseQuantity'], $line['invoiced']);
                    $taxByType[$itemTax->tax_type_id] = ($taxByType[$itemTax->tax_type_id] ?? BigDecimal::zero())->plus($taxPart);
                    $taxComponents[] = new TaxComponent(
                        (int) $itemTax->tax_type_id, '', (int) $itemTax->tax_rate_id, (string) $itemTax->rate,
                        (string) $taxablePart, (string) $taxPart, null, null, null, true,
                    );
                }

                $totals['net'] = $totals['net']->plus($net);
                $totals['tax'] = $totals['tax']->plus($tax);
                $totals['cost'] = $totals['cost']->plus($cost);

                if ($restock) {
                    $stockMovements[] = new StockMovementData(
                        productId: (int) $item->product_id,
                        warehouseId: (int) $invoice->warehouse_id,
                        locationId: (int) $item->location_id,
                        quantity: (string) $line['baseQuantity'],
                        movementType: MovementType::SalesReturn,
                        enteredUnitId: (int) $item->unit_id,
                        enteredQuantity: (string) $line['quantity'],
                        conversionFactor: (string) $item->conversion_factor,
                        unitCost: (string) $unitCost,
                        batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                        sourceLineId: (int) $row->id,
                    );
                }

                $item->forceFill(['returned_base_quantity' => (string) Decimal::quantity($line['returnedBefore']->plus($line['baseQuantity']))])->save();
            }

            $grandTotal = Decimal::money($totals['net']->plus($totals['tax']));
            $date = $return->return_date->toDateString();

            $this->inventory->post(SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number, $date, $stockMovements);

            $journal = $this->journals->post($this->buildJournal($invoice, $return, $lines, $totals, $taxByType, $grandTotal));

            $this->customerLedger->record(
                (int) $invoice->customer_id, $date, SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number,
                BigDecimal::zero(), $grandTotal, (int) $journal->id,
                $invoice->sales_representative_id !== null ? (int) $invoice->sales_representative_id : null,
                "Return {$return->return_number} against {$invoice->invoice_number}",
            );
            $this->taxRecorder->record(
                $taxComponents, TaxRecorder::OUTPUT, SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number,
                $date, (int) $journal->id, customerId: (int) $invoice->customer_id, negate: true,
            );

            $this->creditInvoice($invoice, $grandTotal);

            $return->forceFill([
                'status' => DocumentStatus::Posted,
                'net_total' => (string) Decimal::money($totals['net']),
                'tax_total' => (string) Decimal::money($totals['tax']),
                'grand_total' => (string) $grandTotal,
                'cost_total' => (string) Decimal::money($totals['cost']),
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ])->save();

            $this->auditLogger->record('sales_return_posted', 'sales', $return, newValues: [
                'return_number' => $return->return_number,
                'invoice_number' => $invoice->invoice_number,
                'journal_entry' => $journal->entry_number,
                'grand_total' => (string) $grandTotal,
            ]);

            return $return;
        });
    }

    private function portion(string $amount, BigDecimal $part, BigDecimal $whole): BigDecimal
    {
        if ($whole->isZero()) {
            return BigDecimal::zero();
        }

        return Decimal::of($amount)->multipliedBy($part)->dividedBy($whole, 6, RoundingMode::HALF_UP);
    }

    private function portionDelta(string $amount, BigDecimal $before, BigDecimal $quantity, BigDecimal $whole): BigDecimal
    {
        return Decimal::money($this->portion($amount, $before->plus($quantity), $whole))->minus(Decimal::money($this->portion($amount, $before, $whole)));
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array{net: BigDecimal, tax: BigDecimal, cost: BigDecimal}  $totals
     * @param  array<int, BigDecimal>  $taxByType
     */
    private function buildJournal(SalesInvoice $invoice, SalesReturn $return, array $lines, array $totals, array $taxByType, BigDecimal $grandTotal): JournalEntryData
    {
        $dims = [
            'customer_id' => (int) $invoice->customer_id,
            'sales_representative_id' => $invoice->sales_representative_id !== null ? (int) $invoice->sales_representative_id : null,
        ];
        $warehouseDims = ['warehouse_id' => (int) $invoice->warehouse_id] + $dims;
        $narration = "Sales return {$return->return_number} against {$invoice->invoice_number}";

        $journalLines = [];
        if (Decimal::money($totals['net'])->isPositive()) {
            $journalLines[] = JournalLineData::debit($this->accounts->idFor(AccountMappingKey::SalesReturns), $totals['net'], $narration, $dims);
        }
        foreach ($taxByType as $taxTypeId => $amount) {
            if (Decimal::money($amount)->isZero()) {
                continue;
            }
            $accountId = DB::table('tax_types')->where('id', $taxTypeId)->value('output_account_id')
                ?? throw new BusinessRuleException('TAX_ACCOUNT_MISSING', "Tax type #{$taxTypeId} has no output tax account.");
            $journalLines[] = JournalLineData::debit((int) $accountId, $amount, $narration, $dims + ['tax_type_id' => (int) $taxTypeId]);
        }
        if ($grandTotal->isPositive()) {
            $journalLines[] = JournalLineData::credit($this->accounts->idFor(AccountMappingKey::AccountsReceivable), $grandTotal, $narration, $dims);
        }

        $cogs = BigDecimal::zero();
        $freeIssueCost = BigDecimal::zero();
        foreach ($lines as $line) {
            if ($line['input']['stock_condition'] !== 'sellable' || ! $line['item']->product->is_stock_tracked) {
                continue;
            }
            $cost = Decimal::money(Decimal::cost($line['item']->unit_cost)->multipliedBy($line['baseQuantity']));
            if ($line['item']->is_free_issue) {
                $freeIssueCost = $freeIssueCost->plus($cost);
            } else {
                $cogs = $cogs->plus($cost);
            }
        }
        $totalCost = Decimal::money($cogs->plus($freeIssueCost));
        if ($totalCost->isPositive()) {
            $journalLines[] = JournalLineData::debit($this->inventoryAccounts->forWarehouse($invoice->warehouse), $totalCost, $narration, $warehouseDims);
            if (Decimal::money($cogs)->isPositive()) {
                $journalLines[] = JournalLineData::credit($this->accounts->idFor(AccountMappingKey::CostOfGoodsSold), $cogs, $narration, $warehouseDims);
            }
            if (Decimal::money($freeIssueCost)->isPositive()) {
                $journalLines[] = JournalLineData::credit($this->accounts->idFor(AccountMappingKey::FreeIssueExpense), $freeIssueCost, $narration, $warehouseDims);
            }
        }

        return new JournalEntryData(
            branchId: (int) $return->branch_id,
            entryDate: $return->return_date->toDateString(),
            source: JournalSource::SalesReturn,
            narration: $narration,
            lines: $journalLines,
            sourceType: SalesReturn::SOURCE_TYPE,
            sourceId: (int) $return->id,
            sourceEvent: 'posting',
            sourceReference: $return->return_number,
        );
    }

    /**
     * Reduces what the invoice still owes by the value returned, never below zero.
     */
    private function creditInvoice(SalesInvoice $invoice, BigDecimal $amount): void
    {
        $applied = Decimal::money($amount->isGreaterThan($invoice->balance_due) ? Decimal::of($invoice->balance_due) : $amount);
        if (! $applied->isPositive()) {
            return;
        }

        $credited = Decimal::money(Decimal::of($invoice->amount_credited)->plus($applied));
        $balance = Decimal::money(Decimal::of($invoice->balance_due)->minus($applied));
        $invoice->forceFill([
            'amount_credited' => (string) $credited,
            'balance_due' => (string) $balance,
            'payment_status' => match (true) {
                $balance->isZero() => PaymentStatus::Paid,
                default => PaymentStatus::Partial,
            },
        ])->save();
    }
}
