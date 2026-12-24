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
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Models\InventoryValuation;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\InventoryAccountResolver;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Products\Services\PriceResolver;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Tax\Data\TaxComponent;
use App\Modules\Tax\Services\TaxCalculator;
use App\Modules\Tax\Services\TaxRecorder;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Customer returns. A return is created and posted in one step: sellable goods go back into
 * the warehouse they were sold from, damaged or expired goods go to the branch's Returns &
 * Damages store (see UnsellableReturnStore).
 *
 * Against a posted invoice: restocked into the invoice warehouse at the original cost, and the
 * credit is applied to what the invoice still owes; the rest stays on the customer account.
 * Free goods the kept purchase no longer earns are taken off the credit (FreeIssueReturnService).
 *
 * Without an invoice (goods sold before the system went live): the credit goes to the customer
 * account only, restocked at the current average cost into the chosen warehouse.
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
        private readonly PriceResolver $prices,
        private readonly UnitConversionService $units,
        private readonly TaxCalculator $taxes,
        private readonly CustomerVisibility $customers,
        private readonly InventoryVisibility $stock,
        private readonly InvoiceVisibility $visibility,
        private readonly UnsellableReturnStore $unsellable,
        private readonly FreeIssueReturnService $freeIssueReturns,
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
            $restocked = [];
            $store = $this->unsellable->forBranch((int) $invoice->branch_id);

            // Amounts first, so free goods no longer earned can be taken off before anything is written.
            foreach ($lines as $index => $line) {
                $item = $line['item'];
                // Cumulative share keeps the sum of all partial returns equal to the invoice line.
                $share = fn (string $amount): BigDecimal => Decimal::money($this->portion($amount, $line['returnedBefore']->plus($line['baseQuantity']), $line['invoiced']))
                    ->minus(Decimal::money($this->portion($amount, $line['returnedBefore'], $line['invoiced'])));

                $lines[$index]['net'] = $share((string) $item->net_amount);
                $lines[$index]['tax'] = $share((string) $item->tax_amount);
                $lines[$index]['deduction'] = Decimal::money(0);
                $lines[$index]['taxes'] = [];
                foreach ($item->taxes as $itemTax) {
                    $lines[$index]['taxes'][(int) $itemTax->tax_rate_id] = [
                        'type' => (int) $itemTax->tax_type_id, 'rate' => (string) $itemTax->rate,
                        'tax' => $this->portionDelta((string) $itemTax->tax_amount, $line['returnedBefore'], $line['baseQuantity'], $line['invoiced']),
                        'taxable' => $this->portionDelta((string) $itemTax->taxable_amount, $line['returnedBefore'], $line['baseQuantity'], $line['invoiced']),
                    ];
                }
            }
            $lines = $this->freeIssueReturns->apply($invoice, $lines);

            foreach ($lines as $index => $line) {
                $item = $line['item'];
                $net = $line['net'];
                $tax = $line['tax'];
                $unitCost = Decimal::cost($item->unit_cost);
                $restock = $line['input']['stock_condition'] === 'sellable' && $item->product->is_stock_tracked;
                $toStore = $line['input']['stock_condition'] !== 'sellable'
                    && $this->unsellable->accepts($item->product, $item->batch_id !== null ? (int) $item->batch_id : null) ? $store : null;

                $row = $return->items()->create([
                    'line_number' => $index + 1,
                    'sales_invoice_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id,
                    'stock_condition' => $line['input']['stock_condition'],
                    'return_warehouse_id' => $toStore->id ?? $invoice->warehouse_id,
                    'return_location_id' => $toStore?->defaultLocationId() ?? $item->location_id,
                    'batch_id' => $item->batch_id,
                    'quantity' => (string) $line['quantity'],
                    'conversion_factor' => (string) $item->conversion_factor,
                    'base_quantity' => (string) $line['baseQuantity'],
                    'unit_price' => (string) $item->unit_price,
                    'net_amount' => (string) $net,
                    'tax_amount' => (string) $tax,
                    'line_total' => (string) $net->plus($tax),
                    'free_issue_deduction' => (string) $line['deduction'],
                    'unit_cost' => (string) $unitCost,
                ]);

                foreach ($line['taxes'] as $rateId => $part) {
                    $taxByType[$part['type']] = ($taxByType[$part['type']] ?? BigDecimal::zero())->plus($part['tax']);
                    $taxComponents[] = new TaxComponent(
                        $part['type'], '', (int) $rateId, $part['rate'],
                        (string) $part['taxable'], (string) $part['tax'], null, null, null, true,
                    );
                }

                $totals['net'] = $totals['net']->plus($net);
                $totals['tax'] = $totals['tax']->plus($tax);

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
                        returnOfMovementId: $this->issueMovementId((int) $invoice->id, (int) $item->id),
                    );
                    $restocked[(int) $row->id] = ['row' => $row, 'free' => (bool) $item->is_free_issue];
                } elseif ($toStore !== null) {
                    $stockMovements[] = $this->unsellable->receipt($toStore, $row);
                }

                $item->forceFill(['returned_base_quantity' => (string) Decimal::quantity($line['returnedBefore']->plus($line['baseQuantity']))])->save();
            }

            $grandTotal = Decimal::money($totals['net']->plus($totals['tax']));
            $date = $return->return_date->toDateString();

            $posted = $this->inventory->post(SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number, $date, $stockMovements);

            // The cost that went back into stock is what the FIFO layers say, not the line average.
            $cogs = BigDecimal::zero();
            $freeIssueCost = BigDecimal::zero();
            foreach ($posted as $movement) {
                $restock = $restocked[(int) $movement->source_line_id] ?? null;
                if ($restock === null) {
                    continue;
                }
                $cost = Decimal::money($movement->total_cost);
                $restock['row']->forceFill(['unit_cost' => (string) $movement->unit_cost])->save();
                $totals['cost'] = $totals['cost']->plus($cost);
                if ($restock['free']) {
                    $freeIssueCost = $freeIssueCost->plus($cost);
                } else {
                    $cogs = $cogs->plus($cost);
                }
            }

            // Nothing to post when the credit is zero and no stock value comes back.
            $journal = null;
            if ($grandTotal->isPositive() || Decimal::money($cogs->plus($freeIssueCost))->isPositive()) {
                $journal = $this->journals->post($this->buildJournal(
                    $return, $invoice->warehouse, "against {$invoice->invoice_number}", $totals['net'], $taxByType, $grandTotal, $cogs, $freeIssueCost,
                ));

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
            }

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
                'journal_entry' => $journal?->entry_number,
                'grand_total' => (string) $grandTotal,
            ]);

            return $return;
        });
    }

    private function issueMovementId(int $invoiceId, int $invoiceItemId): ?int
    {
        $id = StockMovement::query()
            ->where('source_type', SalesInvoice::SOURCE_TYPE)->where('source_id', $invoiceId)
            ->where('source_line_id', $invoiceItemId)->where('movement_type', MovementType::SalesIssue->value)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * A return for goods that have no invoice in the system.
     *
     * With "against", the goods were handed back while that invoice was being made: the credit is
     * deducted from what the invoice owes, and any excess stays on the customer account.
     *
     * The unit price defaults to the customer's current list price. Without "sales.prices.override"
     * the user cannot credit more than that price.
     *
     * @param  array{customer: string, warehouse_id: string, return_date: string, reason?: ?string, origin?: string, client_reference?: ?string, mobile_device_id?: ?int, items: list<array{product_id: string, unit_code: string, quantity: string, unit_price?: ?string, stock_condition: string}>}  $data
     */
    public function createWithoutInvoice(User $user, array $data, ?SalesInvoice $against = null): SalesReturn
    {
        if (! empty($data['client_reference'])) {
            $existing = SalesReturn::query()->where('client_reference', $data['client_reference'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $customer = Customer::query()->where('ulid', $data['customer'])->first();
        if ($customer === null || ! $this->customers->canSee($user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_FOUND', 'The customer was not found.', status: 404);
        }
        $warehouse = Warehouse::query()->where('ulid', $data['warehouse_id'])->first()
            ?? throw new BusinessRuleException('WAREHOUSE_NOT_FOUND', 'The warehouse was not found.', status: 404);
        $this->stock->assertMaySellFrom($user, (int) $warehouse->id);
        if (! $warehouse->is_sellable_stock) {
            throw new BusinessRuleException('WAREHOUSE_NOT_SELLABLE', "Warehouse {$warehouse->code} does not hold sellable stock.");
        }

        $repId = $this->visibility->restrictedRepresentativeId($user)
            ?: $customer->default_sales_representative_id
            ?: $warehouse->sales_representative_id;
        $mayOverride = $user->hasPermission('sales.prices.override');

        return DB::transaction(function () use ($data, $customer, $warehouse, $repId, $mayOverride, $against): SalesReturn {
            $date = $data['return_date'];
            $return = SalesReturn::query()->create([
                'return_number' => $this->numbers->next('sales_return', $date, (int) $warehouse->branch_id),
                'branch_id' => $warehouse->branch_id,
                'customer_id' => $customer->id,
                'sales_invoice_id' => $against?->id,
                'sales_representative_id' => $repId,
                'return_date' => $date,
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
            $locationId = $warehouse->defaultLocationId();
            $store = $this->unsellable->forBranch((int) $warehouse->branch_id);

            foreach (array_values($data['items']) as $index => $input) {
                $product = Product::query()->where('ulid', $input['product_id'])->first()
                    ?? throw new BusinessRuleException('PRODUCT_NOT_FOUND', 'A returned product was not found.');
                $unitId = (int) (UnitOfMeasure::query()->where('code', $input['unit_code'])->value('id')
                    ?? throw new BusinessRuleException('UNIT_NOT_FOUND', "Unit {$input['unit_code']} was not found."));
                if (! in_array($input['stock_condition'], self::CONDITIONS, true)) {
                    throw new BusinessRuleException('INVALID_STOCK_CONDITION', 'Stock condition must be sellable, damaged or expired.');
                }
                $quantity = Decimal::quantity($input['quantity']);
                if (! $quantity->isPositive()) {
                    throw new BusinessRuleException('INVALID_RETURN_QUANTITY', 'Return quantity must be greater than zero.');
                }

                $resolved = $this->prices->resolve($product->id, $unitId, null, $date, $customer);
                $requested = isset($input['unit_price']) ? Decimal::of($input['unit_price']) : null;
                if (! $mayOverride && $resolved === null) {
                    throw new BusinessRuleException('PRICE_NOT_FOUND', "No selling price is configured for {$product->code}; ask the office to record this return.");
                }
                if (! $mayOverride && $requested !== null && $requested->isGreaterThan($resolved['price'])) {
                    throw new BusinessRuleException('PRICE_OVERRIDE_NOT_ALLOWED', "The credit price of {$product->code} cannot be above {$resolved['price']}.", status: 403);
                }
                $unitPrice = ($requested ?? ($resolved !== null ? Decimal::of($resolved['price']) : null))?->toScale(4, RoundingMode::HalfUp)
                    ?? throw new BusinessRuleException('PRICE_NOT_FOUND', "Enter the price to credit for {$product->code}.");

                $calculation = $this->taxes->calculate(
                    (string) Decimal::money($quantity->multipliedBy($unitPrice)),
                    $product->tax_category_id !== null ? (int) $product->tax_category_id : null,
                    $date,
                    $resolved['includes_tax'] ?? false,
                );

                $factor = $this->units->factorToBase($product, $unitId);
                $baseQuantity = Decimal::quantity($quantity->multipliedBy($factor));
                $restock = $input['stock_condition'] === 'sellable' && $product->is_stock_tracked;
                $unitCost = $this->currentCost($product, (int) $warehouse->id);
                $cost = $restock ? Decimal::money($unitCost->multipliedBy($baseQuantity)) : BigDecimal::zero();
                $toStore = $input['stock_condition'] !== 'sellable' && $this->unsellable->accepts($product, null) ? $store : null;

                $row = $return->items()->create([
                    'line_number' => $index + 1,
                    'sales_invoice_item_id' => null,
                    'product_id' => $product->id,
                    'unit_id' => $unitId,
                    'stock_condition' => $input['stock_condition'],
                    'return_warehouse_id' => $toStore->id ?? $warehouse->id,
                    'return_location_id' => $toStore?->defaultLocationId() ?? $locationId,
                    'batch_id' => null,
                    'quantity' => (string) $quantity,
                    'conversion_factor' => $factor,
                    'base_quantity' => (string) $baseQuantity,
                    'unit_price' => (string) $unitPrice,
                    'net_amount' => $calculation->netAmount,
                    'tax_amount' => $calculation->taxAmount,
                    'line_total' => $calculation->grossAmount,
                    'unit_cost' => (string) $unitCost,
                ]);

                foreach ($calculation->components as $component) {
                    $taxByType[$component->taxTypeId] = ($taxByType[$component->taxTypeId] ?? BigDecimal::zero())->plus($component->taxAmount);
                    $taxComponents[] = $component;
                }

                $totals['net'] = $totals['net']->plus($calculation->netAmount);
                $totals['tax'] = $totals['tax']->plus($calculation->taxAmount);
                $totals['cost'] = $totals['cost']->plus($cost);

                if ($restock) {
                    $stockMovements[] = new StockMovementData(
                        productId: (int) $product->id,
                        warehouseId: (int) $warehouse->id,
                        locationId: $locationId,
                        quantity: (string) $baseQuantity,
                        movementType: MovementType::SalesReturn,
                        enteredUnitId: $unitId,
                        enteredQuantity: (string) $quantity,
                        conversionFactor: $factor,
                        unitCost: (string) $unitCost,
                        sourceLineId: (int) $row->id,
                    );
                } elseif ($toStore !== null) {
                    $stockMovements[] = $this->unsellable->receipt($toStore, $row);
                }
            }

            $grandTotal = Decimal::money($totals['net']->plus($totals['tax']));

            $this->inventory->post(SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number, $date, $stockMovements);

            $journal = $this->journals->post($this->buildJournal(
                $return, $warehouse, $against === null ? 'without invoice' : "with {$against->invoice_number}", $totals['net'], $taxByType, $grandTotal, Decimal::money($totals['cost']), BigDecimal::zero(),
            ));

            $this->customerLedger->record(
                (int) $customer->id, $date, SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number,
                BigDecimal::zero(), $grandTotal, (int) $journal->id,
                $repId !== null ? (int) $repId : null,
                "Return {$return->return_number} ".($against === null ? 'without invoice' : "with {$against->invoice_number}"),
            );
            $this->taxRecorder->record(
                $taxComponents, TaxRecorder::OUTPUT, SalesReturn::SOURCE_TYPE, (int) $return->id, $return->return_number,
                $date, (int) $journal->id, customerId: (int) $customer->id, negate: true,
            );

            if ($against !== null) {
                $this->creditInvoice($against, $grandTotal);
            }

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
                'invoice_number' => $against?->invoice_number,
                'journal_entry' => $journal->entry_number,
                'grand_total' => (string) $grandTotal,
            ]);

            return $return;
        });
    }

    /**
     * Average cost held in the warehouse; the product's standard cost when it has never held stock.
     */
    private function currentCost(Product $product, int $warehouseId): BigDecimal
    {
        $average = Decimal::cost(InventoryValuation::query()->where('product_id', $product->id)->where('warehouse_id', $warehouseId)->value('average_unit_cost') ?? 0);

        return $average->isPositive() ? $average : Decimal::cost($product->standard_cost ?? 0);
    }

    private function portion(string $amount, BigDecimal $part, BigDecimal $whole): BigDecimal
    {
        if ($whole->isZero()) {
            return BigDecimal::zero();
        }

        return Decimal::of($amount)->multipliedBy($part)->dividedBy($whole, 6, RoundingMode::HalfUp);
    }

    private function portionDelta(string $amount, BigDecimal $before, BigDecimal $quantity, BigDecimal $whole): BigDecimal
    {
        return Decimal::money($this->portion($amount, $before->plus($quantity), $whole))->minus(Decimal::money($this->portion($amount, $before, $whole)));
    }

    /**
     * @param  array<int, BigDecimal>  $taxByType
     */
    private function buildJournal(SalesReturn $return, Warehouse $warehouse, string $against, BigDecimal $net, array $taxByType, BigDecimal $grandTotal, BigDecimal $cogs, BigDecimal $freeIssueCost): JournalEntryData
    {
        $dims = [
            'customer_id' => (int) $return->customer_id,
            'sales_representative_id' => $return->sales_representative_id !== null ? (int) $return->sales_representative_id : null,
        ];
        $warehouseDims = ['warehouse_id' => (int) $warehouse->id] + $dims;
        $narration = "Sales return {$return->return_number} {$against}";

        $journalLines = [];
        if (Decimal::money($net)->isPositive()) {
            $journalLines[] = JournalLineData::debit($this->accounts->idFor(AccountMappingKey::SalesReturns), $net, $narration, $dims);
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

        $totalCost = Decimal::money($cogs->plus($freeIssueCost));
        if ($totalCost->isPositive()) {
            $journalLines[] = JournalLineData::debit($this->inventoryAccounts->forWarehouse($warehouse), $totalCost, $narration, $warehouseDims);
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
