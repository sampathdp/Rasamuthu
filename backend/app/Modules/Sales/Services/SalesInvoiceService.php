<?php

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Collections\Services\CashSaleSettlementService;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\BranchGuard;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Services\InventoryAccountResolver;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Pricing\Services\DiscountPolicyService;
use App\Modules\Pricing\Services\PriceResolutionService;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\PriceResolver;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Enums\SaleType;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Tax\Data\TaxComponent;
use App\Modules\Tax\Services\TaxCalculator;
use App\Modules\Tax\Services\TaxRecorder;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Sales invoice lifecycle: draft (server-side pricing and tax) -> posted -> (reversed).
 *
 * With "apply_free_issues" the free lines of the products' free-issue schemes are added by the
 * server (FreeIssueService); otherwise those sent are only verified.
 *
 * A stock line is priced from the batches it will come out of, oldest first (BatchPricingService),
 * and split when their prices differ; without a batch price the price list applies.
 *
 * The server always recalculates discounts, tax and totals. A client's unit price is used only
 * on web invoices, or when the caller passes "trust_client_prices" (a mobile invoice from a
 * user holding sales.prices.override); it is never accepted below the minimum price.
 *
 * Draft creation also validates every chargeable line's discount (line discount plus its share
 * of the invoice discount) against the configured discount limits (DiscountPolicyService).
 *
 * Posting, in ONE database transaction:
 *  - credit-limit check under a customer row lock (credit sales; CreditControlService);
 *  - stock issue through InventoryLedgerService (FIFO cost, oversell protection);
 *  - journal:  Dr Accounts receivable (grand total)
 *              Dr Sales discounts      Cr Sales revenue (gross, excl. tax)
 *              Cr Output tax per tax type
 *              Dr Cost of goods sold / Free-issue expense   Cr Inventory
 *              +/- Rounding difference
 *  - customer sub-ledger debit, tax register rows and an audit record.
 */
class SalesInvoiceService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly UnitConversionService $units,
        private readonly PriceResolver $prices,
        private readonly TaxCalculator $taxes,
        private readonly TaxRecorder $taxRecorder,
        private readonly InventoryLedgerService $inventory,
        private readonly InventoryAccountResolver $inventoryAccounts,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly CustomerLedgerService $customerLedger,
        private readonly AuditLogger $auditLogger,
        private readonly CreditControlService $creditControl,
        private readonly DiscountPolicyService $discountPolicy,
        private readonly CashSaleSettlementService $cashSales,
        private readonly BatchPricingService $batchPricing,
        private readonly PriceResolutionService $priceResolution,
        private readonly FreeIssueService $freeIssues,
    ) {}

    /**
     * The quantities and unit prices an invoice with these lines would get, without saving it.
     *
     * @param  array{customer_id: int, warehouse_id: int, invoice_date: string, price_list_id?: int|null, items: list<array<string, mixed>>}  $data
     * @return list<list<array{quantity: string, unit_price: string|null, source: string}>>
     */
    public function previewPrices(array $data): array
    {
        $customer = Customer::query()->findOrFail($data['customer_id']);
        $warehouse = Warehouse::query()->findOrFail($data['warehouse_id']);
        $taken = [];

        return array_map(function (array $item) use ($data, $customer, $warehouse, &$taken): array {
            $product = Product::query()->findOrFail($item['product_id']);
            [, $tranches] = $this->batchTranches($product, $item, $customer, $warehouse, $data['price_list_id'] ?? null, $data['invoice_date'], $taken);

            return array_map(fn (array $tranche): array => [
                'quantity' => (string) Decimal::quantity($tranche['quantity']),
                'unit_price' => (bool) ($item['is_free_issue'] ?? false) ? '0.0000' : $tranche['price'],
                'source' => $tranche['source'],
            ], $tranches);
        }, array_values($data['items']));
    }

    /**
     * @param  array<string, mixed>  $data  validated invoice payload (see StoreSalesInvoiceRequest)
     */
    public function createDraft(array $data): SalesInvoice
    {
        return $this->writeDraft($data);
    }

    /**
     * Edits an invoice. A draft is rewritten in place and keeps its number. A posted invoice is
     * never changed: it is reversed and a corrected invoice is posted in its place under a new
     * number, all in one transaction. The reversal rules apply, so an invoice with receipts,
     * credit notes or returns against it cannot be edited.
     *
     * @param  array<string, mixed>  $data  validated invoice payload (see StoreSalesInvoiceRequest)
     */
    public function edit(SalesInvoice $invoice, array $data, bool $post, ?string $reason = null): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $data, $post, $reason): SalesInvoice {
            /** @var SalesInvoice $locked */
            $locked = SalesInvoice::query()->with('items')->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->invoice_type !== 'standard' || ! in_array($locked->status, [DocumentStatus::Draft, DocumentStatus::Posted], true)) {
                throw new BusinessRuleException('DOCUMENT_NOT_EDITABLE', "Invoice {$locked->invoice_number} cannot be edited.", status: 409);
            }
            if ((int) $data['branch_id'] !== (int) $locked->branch_id) {
                throw new BusinessRuleException('BRANCH_MISMATCH', 'An invoice cannot be moved to another branch.');
            }

            // What the edit screen does not send is carried over from the invoice being edited.
            foreach (['daily_sales_session_id', 'price_list_id', 'latitude', 'longitude', 'mobile_device_id'] as $field) {
                $data[$field] ??= $locked->{$field};
            }
            $data['origin'] = $locked->origin;
            foreach ($data['items'] as $key => $item) {
                $previous = $locked->items->first(fn ($line): bool => (int) $line->product_id === (int) $item['product_id']
                    && $line->is_free_issue === (bool) ($item['is_free_issue'] ?? false));
                $data['items'][$key]['batch_id'] ??= $previous?->batch_id;
            }
            unset($data['invoice_number'], $data['client_reference']);

            if ($locked->status === DocumentStatus::Draft) {
                $draft = $this->writeDraft($data, $locked);
                $this->auditLogger->record('sales_invoice_edited', 'sales', $draft,
                    ['grand_total' => (string) $invoice->grand_total], ['grand_total' => (string) $draft->grand_total], $reason);

                return $post ? $this->post($draft) : $draft;
            }

            if ($reason === null || trim($reason) === '') {
                throw new BusinessRuleException('EDIT_REASON_REQUIRED', 'Give the reason for editing a posted invoice.');
            }

            $this->reverse($locked, "Edited: {$reason}");
            $replacement = $this->post($this->writeDraft($data));
            $this->auditLogger->record('sales_invoice_replaced', 'sales', $replacement,
                ['invoice_number' => $locked->invoice_number, 'grand_total' => (string) $locked->grand_total],
                ['invoice_number' => $replacement->invoice_number, 'grand_total' => (string) $replacement->grand_total], $reason);

            return $replacement;
        });
    }

    /**
     * Creates a draft, or rewrites $existing (a locked draft) with the same number.
     *
     * @param  array<string, mixed>  $data
     */
    private function writeDraft(array $data, ?SalesInvoice $existing = null): SalesInvoice
    {
        if (! empty($data['client_reference'])) {
            $existing = SalesInvoice::query()->where('client_reference', $data['client_reference'])->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($data, $existing): SalesInvoice {
            $customer = Customer::query()->findOrFail($data['customer_id']);
            $warehouse = Warehouse::query()->findOrFail($data['warehouse_id']);
            $saleType = SaleType::from($data['sale_type']);
            $date = (string) $data['invoice_date'];
            $data['items'] = $this->freeIssues->resolve(array_values($data['items']), $date, (bool) ($data['apply_free_issues'] ?? false));
            $priceListId = $data['price_list_id'] ?? $customer->price_list_id;
            $trustClientPrices = ($data['origin'] ?? 'web') === 'web' || ($data['trust_client_prices'] ?? false) === true;
            // Web callers say whether the user may enter their own price (sales.prices.override).
            $allowPriceOverride = (bool) ($data['allow_price_override'] ?? true);

            if ($customer->status !== 'active') {
                throw new BusinessRuleException('CUSTOMER_NOT_ACTIVE', "Customer {$customer->code} is {$customer->status}.");
            }
            if (! $warehouse->is_sellable_stock) {
                throw new BusinessRuleException('WAREHOUSE_NOT_SELLABLE', "Warehouse {$warehouse->code} does not hold sellable stock.");
            }

            app(BranchGuard::class)->assertSameBranch((int) $data['branch_id'], [
                'customers' => [$customer->id],
                'warehouses' => [$warehouse->id],
                'products' => array_column($data['items'], 'product_id'),
                'sales_representatives' => [$data['sales_representative_id'] ?? null],
            ]);

            $lines = [];
            $pricesIncludeTax = null;
            $taken = [];
            foreach ($data['items'] as $item) {
                $product = Product::query()->findOrFail($item['product_id']);
                if (! $product->is_sellable || $product->status !== 'active') {
                    throw new BusinessRuleException('PRODUCT_NOT_SELLABLE', "Product {$product->code} cannot be sold.");
                }

                $isFree = (bool) ($item['is_free_issue'] ?? false);
                [$resolved, $tranches] = $this->batchTranches($product, $item, $customer, $warehouse, $data['price_list_id'] ?? null, $date, $taken);
                $priced = $this->priceLines($product, $item, $resolved, $tranches, $warehouse, $isFree, $trustClientPrices, $allowPriceOverride);
                $lineIncludesTax = $resolved['includes_tax'] ?? false;
                $pricesIncludeTax ??= $lineIncludesTax;
                $factor = $this->units->factorToBase($product, (int) $item['unit_id']);

                $grosses = array_map(fn (array $part): BigDecimal => Decimal::money($part['quantity']->multipliedBy($part['price'])), $priced);
                $gross = array_reduce($grosses, fn (BigDecimal $sum, BigDecimal $value): BigDecimal => $sum->plus($value), BigDecimal::zero());
                // A flat line discount is entered once and shared over the split lines.
                $flat = ! $isFree && isset($item['discount_amount']) ? $this->lineDiscount($gross, $item) : null;
                $flatLeft = $flat;

                foreach ($priced as $position => $part) {
                    $share = match (true) {
                        $isFree => BigDecimal::zero(),
                        $flat === null => $this->lineDiscount($grosses[$position], $item),
                        $position === array_key_last($priced) || $gross->isZero() => $flatLeft,
                        default => Decimal::money($flat->multipliedBy($grosses[$position])->dividedBy($gross, 6, RoundingMode::HalfUp)),
                    };
                    $flatLeft = $flatLeft?->minus($share);

                    $lines[] = [
                        'index' => count($lines), 'product' => $product, 'item' => $item, 'isFree' => $isFree,
                        'unitPrice' => $part['price'], 'priceSource' => $part['source'], 'factor' => $factor,
                        'quantity' => $part['quantity'], 'gross' => $grosses[$position], 'discount' => $share,
                        'includesTax' => $lineIncludesTax,
                    ];
                }
            }

            $this->allocateInvoiceDiscount($lines, Decimal::money($data['invoice_discount_amount'] ?? 0));

            $attributes = [
                'invoice_type' => 'standard',
                'sale_type' => $saleType,
                'branch_id' => $data['branch_id'],
                'customer_id' => $customer->id,
                'warehouse_id' => $warehouse->id,
                'sales_representative_id' => $data['sales_representative_id'] ?? $customer->default_sales_representative_id ?? $warehouse->sales_representative_id,
                'daily_sales_session_id' => $data['daily_sales_session_id'] ?? null,
                'sales_route_id' => $customer->sales_route_id,
                'price_list_id' => $priceListId,
                'payment_term_id' => $customer->payment_term_id,
                'invoice_date' => $date,
                'due_date' => $saleType === SaleType::Credit
                    ? CarbonImmutable::parse($date)->addDays((int) $customer->credit_days)->toDateString()
                    : $date,
                'currency_code' => config('erp.base_currency'),
                'prices_include_tax' => (bool) $pricesIncludeTax,
                'invoice_discount_amount' => (string) Decimal::money($data['invoice_discount_amount'] ?? 0),
                'status' => DocumentStatus::Draft,
                'payment_status' => PaymentStatus::Unpaid,
                'origin' => $data['origin'] ?? 'web',
                'mobile_device_id' => $data['mobile_device_id'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'notes' => $data['notes'] ?? null,
            ];

            if ($existing === null) {
                $invoice = SalesInvoice::query()->create($attributes + [
                    'invoice_number' => $data['invoice_number'] ?? $this->numbers->next('sales_invoice', $date, (int) $data['branch_id']),
                    'client_reference' => $data['client_reference'] ?? null,
                ]);
            } else {
                $invoice = $existing;
                $invoice->items()->delete();
                $invoice->unsetRelation('items');
                $invoice->update($attributes);
            }

            foreach ($lines as $line) {
                if (! $line['isFree']) {
                    $this->discountPolicy->assertWithinLimits(
                        $this->discountPolicy->check((string) $line['gross'], (string) $line['discount'], (int) $line['product']->id, $customer, $date),
                        (string) $line['product']->code,
                        $invoice,
                    );
                }
            }

            $totals = ['gross' => BigDecimal::zero(), 'discount' => BigDecimal::zero(), 'net' => BigDecimal::zero(), 'tax' => BigDecimal::zero(), 'total' => BigDecimal::zero()];

            foreach ($lines as $line) {
                $calculation = $this->taxes->calculate(
                    (string) $line['gross']->minus($line['discount']),
                    $line['product']->tax_category_id !== null ? (int) $line['product']->tax_category_id : null,
                    $date,
                    $line['includesTax'],
                );

                $invoiceItem = $invoice->items()->create([
                    'line_number' => $line['index'] + 1,
                    'product_id' => $line['product']->id,
                    'unit_id' => $line['item']['unit_id'],
                    'location_id' => $warehouse->defaultLocationId(),
                    'batch_id' => $line['item']['batch_id'] ?? null,
                    'quantity' => (string) $line['quantity'],
                    'conversion_factor' => $line['factor'],
                    'base_quantity' => (string) Decimal::quantity($line['quantity']->multipliedBy($line['factor'])),
                    'unit_price' => (string) $line['unitPrice'],
                    'price_source' => $line['priceSource'],
                    'gross_amount' => (string) $line['gross'],
                    'discount_percent' => (string) Decimal::of($line['item']['discount_percent'] ?? 0)->toScale(4),
                    'discount_amount' => (string) $line['discount'],
                    'net_amount' => $calculation->netAmount,
                    'tax_category_id' => $line['product']->tax_category_id,
                    'tax_amount' => $calculation->taxAmount,
                    'line_total' => $calculation->grossAmount,
                    'is_free_issue' => $line['isFree'],
                    'free_issue_scheme_id' => $line['item']['free_issue_scheme_id'] ?? null,
                ]);

                foreach ($calculation->components as $component) {
                    $invoiceItem->taxes()->create([
                        'tax_type_id' => $component->taxTypeId,
                        'tax_rate_id' => $component->taxRateId,
                        'rate' => $component->rate,
                        'taxable_amount' => $component->taxableAmount,
                        'tax_amount' => $component->taxAmount,
                    ]);
                }

                $totals['gross'] = $totals['gross']->plus($line['gross']);
                $totals['discount'] = $totals['discount']->plus($line['discount']);
                $totals['net'] = $totals['net']->plus($calculation->netAmount);
                $totals['tax'] = $totals['tax']->plus($calculation->taxAmount);
                $totals['total'] = $totals['total']->plus($calculation->grossAmount);
            }

            $invoice->forceFill([
                'gross_total' => (string) Decimal::money($totals['gross']),
                'line_discount_total' => (string) Decimal::money($totals['discount']->minus($invoice->invoice_discount_amount)),
                'net_total' => (string) Decimal::money($totals['net']),
                'tax_total' => (string) Decimal::money($totals['tax']),
                'grand_total' => (string) Decimal::money($totals['total']),
                'balance_due' => (string) Decimal::money($totals['total']),
            ])->save();

            if ($existing === null) {
                $this->auditLogger->record('sales_invoice_created', 'sales', $invoice, newValues: [
                    'invoice_number' => $invoice->invoice_number,
                    'customer' => $customer->code,
                    'grand_total' => (string) $invoice->grand_total,
                    'origin' => $invoice->origin,
                ]);
            }

            return $invoice;
        });
    }

    /**
     * @param  (\Closure(SalesInvoice): void)|null  $beforeSettlement  runs on the posted invoice before a cash
     *                                                                 sale is collected, so returned goods are deducted first
     */
    public function post(SalesInvoice $invoice, ?\Closure $beforeSettlement = null): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $beforeSettlement): SalesInvoice {
            /** @var SalesInvoice $locked */
            $locked = SalesInvoice::query()->with(['items.product', 'items.taxes', 'warehouse'])->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status !== DocumentStatus::Draft) {
                throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "Invoice {$locked->invoice_number} is already {$locked->status->value}.", status: 409);
            }
            if ($locked->items->isEmpty()) {
                throw new BusinessRuleException('DOCUMENT_EMPTY', 'The invoice has no lines.');
            }

            /** @var Customer $customer */
            $customer = Customer::query()->lockForUpdate()->findOrFail($locked->customer_id);
            if ($locked->sale_type === SaleType::Credit) {
                $this->creditControl->assertCreditAvailable($customer, Decimal::of($locked->grand_total));
            }

            $date = $locked->invoice_date->toDateString();
            $this->assertBatchPricesCurrent($locked, $customer, $date);
            $stockLines = $locked->items->filter(fn ($item) => $item->product->is_stock_tracked)->values();
            $movements = $this->inventory->post(SalesInvoice::SOURCE_TYPE, $locked->id, $locked->invoice_number, $date,
                $stockLines->map(fn ($item): StockMovementData => new StockMovementData(
                    productId: (int) $item->product_id,
                    warehouseId: (int) $locked->warehouse_id,
                    locationId: (int) $item->location_id,
                    quantity: (string) Decimal::of($item->base_quantity)->negated(),
                    movementType: MovementType::SalesIssue,
                    enteredUnitId: (int) $item->unit_id,
                    enteredQuantity: (string) Decimal::of($item->quantity)->negated(),
                    conversionFactor: (string) $item->conversion_factor,
                    batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                    sourceLineId: (int) $item->id,
                ))->all(),
            );

            $costByItem = [];
            foreach ($movements as $movement) {
                $costByItem[(int) $movement->source_line_id] = Decimal::of($movement->total_cost)->abs();
            }

            $costTotal = BigDecimal::zero();
            foreach ($locked->items as $item) {
                $cost = Decimal::money($costByItem[$item->id] ?? 0);
                $costTotal = $costTotal->plus($cost);
                $item->forceFill([
                    'unit_cost' => (string) (Decimal::of($item->base_quantity)->isZero() ? Decimal::cost(0) : Decimal::cost(Decimal::divide($costByItem[$item->id] ?? 0, $item->base_quantity, 6))),
                    'cost_amount' => (string) $cost,
                ])->save();
            }

            $journal = $this->journals->post($this->buildJournal($locked));

            $this->customerLedger->record(
                (int) $locked->customer_id, $date, SalesInvoice::SOURCE_TYPE, (int) $locked->id, $locked->invoice_number,
                Decimal::of($locked->grand_total), BigDecimal::zero(), (int) $journal->id,
                $locked->sales_representative_id !== null ? (int) $locked->sales_representative_id : null,
                "Invoice {$locked->invoice_number}",
            );

            $this->taxRecorder->record(
                $this->taxComponents($locked), TaxRecorder::OUTPUT, SalesInvoice::SOURCE_TYPE, (int) $locked->id,
                $locked->invoice_number, $date, (int) $journal->id, customerId: (int) $locked->customer_id,
            );

            $locked->forceFill([
                'status' => DocumentStatus::Posted,
                'cost_total' => (string) Decimal::money($costTotal),
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ])->save();

            $this->auditLogger->record('sales_invoice_posted', 'sales', $locked, newValues: [
                'invoice_number' => $locked->invoice_number,
                'journal_entry' => $journal->entry_number,
                'grand_total' => (string) $locked->grand_total,
            ]);

            if ($beforeSettlement !== null) {
                $beforeSettlement($locked);
            }

            // BD-09: a cash sale is paid at the point of sale.
            if ($this->cashSales->settle($locked) !== null) {
                $locked->refresh();
            }

            return $locked;
        });
    }

    public function cancelDraft(SalesInvoice $invoice, string $reason): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $reason): SalesInvoice {
            /** @var SalesInvoice $locked */
            $locked = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status !== DocumentStatus::Draft) {
                throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', 'Only draft invoices can be cancelled. Reverse posted invoices instead.', status: 409);
            }

            $locked->forceFill([
                'status' => DocumentStatus::Cancelled,
                'balance_due' => '0',
                'cancelled_at' => now(),
                'cancelled_by' => Auth::id(),
                'cancellation_reason' => $reason,
            ])->save();
            $this->auditLogger->record('sales_invoice_cancelled', 'sales', $locked, ['status' => 'draft'], ['status' => 'cancelled'], $reason);

            return $locked;
        });
    }

    /**
     * Fully reverses a posted invoice that has no payments or credits applied: reverses the
     * journal, returns the stock at its original cost and credits the customer ledger.
     */
    public function reverse(SalesInvoice $invoice, string $reason): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $reason): SalesInvoice {
            // The receipt that paid a cash sale goes first, so the allocation check below passes.
            $this->cashSales->reverseFor($invoice, $reason);

            /** @var SalesInvoice $locked */
            $locked = SalesInvoice::query()->with(['items.taxes'])->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('DOCUMENT_NOT_POSTED', 'Only posted invoices can be reversed.', status: 409);
            }
            if (Decimal::of($locked->amount_paid)->isPositive() || Decimal::of($locked->amount_credited)->isPositive()) {
                throw new BusinessRuleException('INVOICE_HAS_ALLOCATIONS', 'Remove receipt and credit-note allocations before reversing this invoice.');
            }

            if (DB::table('sales_returns')->where('sales_invoice_id', $locked->id)->where('status', DocumentStatus::Posted->value)->exists()) {
                throw new BusinessRuleException('INVOICE_HAS_RETURNS', 'Goods were returned against this invoice, so it can no longer be reversed.', status: 409);
            }

            $original = $this->journals->findBySource(SalesInvoice::SOURCE_TYPE, (int) $locked->id, 'posting')
                ?? throw new BusinessRuleException('JOURNAL_NOT_FOUND', 'The posting journal of this invoice was not found.');
            $reversal = $this->journals->reverse($original, "Invoice {$locked->invoice_number} reversed: {$reason}");
            $reversalDate = $reversal->entry_date->toDateString();

            if (DB::table('stock_movements')->where('source_type', SalesInvoice::SOURCE_TYPE)->where('source_id', $locked->id)->exists()) {
                $this->inventory->reverseSource(SalesInvoice::SOURCE_TYPE, (int) $locked->id, $reversalDate);
            }

            $this->customerLedger->record(
                (int) $locked->customer_id, $reversalDate, SalesInvoice::SOURCE_TYPE, (int) $locked->id, $locked->invoice_number,
                BigDecimal::zero(), Decimal::of($locked->grand_total), (int) $reversal->id,
                $locked->sales_representative_id !== null ? (int) $locked->sales_representative_id : null,
                "Reversal of invoice {$locked->invoice_number}",
            );
            $this->taxRecorder->record(
                $this->taxComponents($locked), TaxRecorder::OUTPUT, SalesInvoice::SOURCE_TYPE, (int) $locked->id,
                $locked->invoice_number, $reversalDate, (int) $reversal->id, customerId: (int) $locked->customer_id, negate: true,
            );

            $locked->forceFill([
                'status' => DocumentStatus::Reversed,
                'balance_due' => '0',
                'reversed_at' => now(),
                'reversed_by' => Auth::id(),
                'reversal_reason' => mb_substr($reason, 0, 500),
            ])->save();
            $this->auditLogger->record('sales_invoice_reversed', 'sales', $locked, ['status' => 'posted'], ['status' => 'reversed', 'journal' => $reversal->entry_number], $reason);

            return $locked;
        });
    }

    private function buildJournal(SalesInvoice $invoice): JournalEntryData
    {
        $dims = [
            'customer_id' => (int) $invoice->customer_id,
            'sales_representative_id' => $invoice->sales_representative_id !== null ? (int) $invoice->sales_representative_id : null,
        ];
        $narration = "Sales invoice {$invoice->invoice_number}";

        $revenue = BigDecimal::zero();
        $discounts = BigDecimal::zero();
        $taxByAccount = [];
        $cogs = BigDecimal::zero();
        $freeIssueCost = BigDecimal::zero();

        foreach ($invoice->items as $item) {
            $grossExTax = $item->is_free_issue ? BigDecimal::zero() : Decimal::of($this->taxes->calculate(
                (string) $item->gross_amount,
                $item->tax_category_id !== null ? (int) $item->tax_category_id : null,
                $invoice->invoice_date->toDateString(),
                (bool) $invoice->prices_include_tax,
            )->netAmount);
            $revenue = $revenue->plus($grossExTax);
            $discounts = $discounts->plus($grossExTax->minus($item->net_amount));

            foreach ($item->taxes as $tax) {
                $taxByAccount[$tax->tax_type_id] = ($taxByAccount[$tax->tax_type_id] ?? BigDecimal::zero())->plus($tax->tax_amount);
            }

            if ($item->is_free_issue) {
                $freeIssueCost = $freeIssueCost->plus($item->cost_amount);
            } else {
                $cogs = $cogs->plus($item->cost_amount);
            }
        }

        $lines = [JournalLineData::debit($this->accounts->idFor(AccountMappingKey::AccountsReceivable), $invoice->grand_total, $narration, $dims)];
        if (Decimal::money($discounts)->isPositive()) {
            $lines[] = JournalLineData::debit($this->accounts->idFor(AccountMappingKey::SalesDiscounts), $discounts, $narration, $dims);
        }
        if (Decimal::money($revenue)->isPositive()) {
            $lines[] = JournalLineData::credit($this->accounts->idFor(AccountMappingKey::SalesRevenue), $revenue, $narration, $dims);
        }

        foreach ($taxByAccount as $taxTypeId => $amount) {
            if (Decimal::money($amount)->isZero()) {
                continue;
            }
            $accountId = DB::table('tax_types')->where('id', $taxTypeId)->value('output_account_id')
                ?? throw new BusinessRuleException('TAX_ACCOUNT_MISSING', "Tax type #{$taxTypeId} has no output tax account.");
            $lines[] = JournalLineData::credit((int) $accountId, $amount, $narration, $dims + ['tax_type_id' => (int) $taxTypeId]);
        }

        $inventoryAccountId = $this->inventoryAccounts->forWarehouse($invoice->warehouse);
        $warehouseDims = ['warehouse_id' => (int) $invoice->warehouse_id] + $dims;
        if (Decimal::money($cogs)->isPositive()) {
            $lines[] = JournalLineData::debit($this->accounts->idFor(AccountMappingKey::CostOfGoodsSold), $cogs, $narration, $warehouseDims);
        }
        if (Decimal::money($freeIssueCost)->isPositive()) {
            $lines[] = JournalLineData::debit($this->accounts->idFor(AccountMappingKey::FreeIssueExpense), $freeIssueCost, "Free issues {$invoice->invoice_number}", $warehouseDims);
        }
        $totalCost = Decimal::money($cogs->plus($freeIssueCost));
        if ($totalCost->isPositive()) {
            $lines[] = JournalLineData::credit($inventoryAccountId, $totalCost, $narration, $warehouseDims);
        }

        $this->balanceRounding($lines, $narration);

        return new JournalEntryData(
            branchId: (int) $invoice->branch_id,
            entryDate: $invoice->invoice_date->toDateString(),
            source: JournalSource::SalesInvoice,
            narration: $narration,
            lines: $lines,
            sourceType: SalesInvoice::SOURCE_TYPE,
            sourceId: (int) $invoice->id,
            sourceEvent: 'posting',
            sourceReference: $invoice->invoice_number,
        );
    }

    /**
     * Absorbs sub-cent differences (from per-line tax rounding) into the rounding account.
     *
     * @param  list<JournalLineData>  $lines
     */
    private function balanceRounding(array &$lines, string $narration): void
    {
        $difference = BigDecimal::zero();
        foreach ($lines as $line) {
            $difference = $difference->plus($line->debit)->minus($line->credit);
        }
        if ($difference->isZero()) {
            return;
        }
        if ($difference->abs()->isGreaterThan('1.00')) {
            throw new BusinessRuleException('INVOICE_TOTALS_INCONSISTENT', "Invoice totals are inconsistent by {$difference}.");
        }

        $roundingAccount = $this->accounts->idFor(AccountMappingKey::RoundingDifference);
        $lines[] = $difference->isPositive()
            ? JournalLineData::credit($roundingAccount, $difference, "Rounding {$narration}")
            : JournalLineData::debit($roundingAccount, $difference->abs(), "Rounding {$narration}");
    }

    /**
     * @return list<TaxComponent>
     */
    private function taxComponents(SalesInvoice $invoice): array
    {
        $components = [];
        foreach ($invoice->items as $item) {
            foreach ($item->taxes as $tax) {
                $components[] = new TaxComponent(
                    (int) $tax->tax_type_id, '', (int) $tax->tax_rate_id, (string) $tax->rate,
                    (string) $tax->taxable_amount, (string) $tax->tax_amount, null, null, null, true,
                );
            }
        }

        return $components;
    }

    /**
     * The price list record of a line and the batches its quantity would come from.
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, BigDecimal>  $taken  base quantity per product used by earlier lines
     * @return array{0: array{price: string, minimum_price: string, includes_tax: bool, price_list_id: int}|null, 1: list<array{quantity: BigDecimal, price: string|null, source: string}>}
     */
    private function batchTranches(Product $product, array $item, Customer $customer, Warehouse $warehouse, ?int $documentPriceListId, string $date, array &$taken): array
    {
        $unitId = (int) $item['unit_id'];
        $resolved = $this->prices->resolve($product->id, $unitId, $documentPriceListId, $date, $customer);
        $quantity = Decimal::quantity($item['quantity']);
        if (! $product->is_stock_tracked) {
            return [$resolved, [['quantity' => $quantity, 'price' => $resolved !== null ? (string) Decimal::of($resolved['price'])->toScale(4) : null, 'source' => 'list']]];
        }

        $priceListId = $resolved['price_list_id'] ?? $documentPriceListId ?? $customer->price_list_id ?? $this->priceResolution->defaultPriceList()?->id;
        $skip = $taken[$product->id] ?? BigDecimal::zero();
        $tranches = $this->batchPricing->tranches(
            $product, (int) $warehouse->id, $unitId, $this->units->factorToBase($product, $unitId), $quantity,
            $priceListId !== null ? (int) $priceListId : null, $resolved['price'] ?? null,
            isset($item['batch_id']) ? (int) $item['batch_id'] : null, $skip,
        );
        $taken[$product->id] = $skip;

        return [$resolved, $tranches];
    }

    /**
     * The invoice lines one requested item becomes, each with its unit price.
     *
     * @param  array<string, mixed>  $item
     * @param  array{price: string, minimum_price: string, includes_tax: bool, price_list_id: int}|null  $resolved
     * @param  list<array{quantity: BigDecimal, price: string|null, source: string}>  $tranches
     * @return list<array{quantity: BigDecimal, price: BigDecimal, source: string}>
     */
    private function priceLines(Product $product, array $item, ?array $resolved, array $tranches, Warehouse $warehouse, bool $isFree, bool $trustClientPrices, bool $allowPriceOverride): array
    {
        $quantity = Decimal::quantity($item['quantity']);
        $single = fn (BigDecimal|string $price, string $source): array => [['quantity' => $quantity, 'price' => Decimal::of($price)->toScale(4), 'source' => $source]];
        if ($isFree) {
            return $single('0', 'free');
        }

        // A price already on the customer's printed receipt is kept, so a sync is never refused.
        if (isset($item['printed_price']) && $this->batchPricing->isKnownPrice(
            $product, (int) $warehouse->id, (int) $item['unit_id'], $this->units->factorToBase($product, (int) $item['unit_id']), (string) $item['printed_price'])) {
            return $single((string) $item['printed_price'], 'printed');
        }

        $requested = $trustClientPrices && isset($item['unit_price']) ? Decimal::of($item['unit_price']) : null;
        $prices = array_column($tranches, 'price');
        $unpriced = in_array(null, $prices, true);
        $confirms = $requested !== null && ! $unpriced && array_filter($prices, fn (string $price): bool => ! $requested->isEqualTo($price)) === [];

        if ($requested === null || $confirms) {
            if ($unpriced) {
                throw new BusinessRuleException('PRICE_NOT_FOUND', "No selling price is configured for {$product->code} on this date.");
            }

            return array_map(fn (array $tranche): array => ['quantity' => $tranche['quantity'], 'price' => Decimal::of($tranche['price'])->toScale(4), 'source' => $tranche['source']], $tranches);
        }

        if (! $allowPriceOverride) {
            if (array_filter($prices) === []) {
                throw new BusinessRuleException('PRICE_NOT_FOUND', "No selling price is configured for {$product->code} on this date.");
            }
            $configured = implode(' and ', array_unique(array_filter($prices)));

            throw new BusinessRuleException('PRICE_OVERRIDE_NOT_ALLOWED', "You are not allowed to change the price of {$product->code}; the configured price is {$configured}.", status: 403);
        }

        // An older batch may be cheaper than today's minimum; its own price is always allowed.
        $isBatchPrice = array_filter($prices, fn (?string $price): bool => $price !== null && $requested->isEqualTo($price)) !== [];
        if ($resolved !== null && ! $isBatchPrice && $requested->isLessThan($resolved['minimum_price'])) {
            throw new BusinessRuleException('PRICE_BELOW_MINIMUM', "The price of {$product->code} is below the minimum selling price {$resolved['minimum_price']}.");
        }

        return $single($requested, 'manual');
    }

    /**
     * Stock may have been sold since a draft was priced; its batch prices must still be the ones
     * the goods will come from.
     */
    private function assertBatchPricesCurrent(SalesInvoice $invoice, Customer $customer, string $date): void
    {
        $taken = [];
        foreach ($invoice->items->sortBy('line_number') as $line) {
            if (! $line->product->is_stock_tracked) {
                continue;
            }
            [, $tranches] = $this->batchTranches($line->product, [
                'unit_id' => $line->unit_id, 'quantity' => (string) $line->quantity, 'batch_id' => $line->batch_id,
            ], $customer, $invoice->warehouse, $invoice->price_list_id !== null ? (int) $invoice->price_list_id : null, $date, $taken);

            if (! in_array($line->price_source, ['batch', 'list'], true)) {
                continue;
            }
            foreach ($tranches as $tranche) {
                $fromBatch = $line->price_source === 'batch' || $tranche['source'] === 'batch';
                if ($fromBatch && ($tranche['price'] === null || ! Decimal::of($line->unit_price)->isEqualTo($tranche['price']))) {
                    throw new BusinessRuleException('PRICE_CHANGED', "The batch price of {$line->product->code} has changed since this draft was saved. Open the invoice, save it again and check the prices.", status: 409);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function lineDiscount(BigDecimal $gross, array $item): BigDecimal
    {
        $discount = isset($item['discount_amount'])
            ? Decimal::money($item['discount_amount'])
            : Decimal::money($gross->multipliedBy($item['discount_percent'] ?? 0)->dividedBy(100, 6, RoundingMode::HalfUp));

        if ($discount->isNegative() || $discount->isGreaterThan($gross)) {
            throw new BusinessRuleException('INVALID_DISCOUNT', 'A line discount cannot be negative or exceed the line amount.');
        }

        return $discount;
    }

    /**
     * Spreads an invoice-level discount over chargeable lines in proportion to their value so
     * that tax is calculated on the discounted amounts. The last line absorbs rounding.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function allocateInvoiceDiscount(array &$lines, BigDecimal $invoiceDiscount): void
    {
        if ($invoiceDiscount->isZero()) {
            return;
        }

        $eligible = array_keys(array_filter($lines, fn (array $line): bool => ! $line['isFree']));
        $base = BigDecimal::zero();
        foreach ($eligible as $key) {
            $base = $base->plus($lines[$key]['gross']->minus($lines[$key]['discount']));
        }
        if ($invoiceDiscount->isGreaterThan($base)) {
            throw new BusinessRuleException('INVALID_DISCOUNT', 'The invoice discount exceeds the invoice value.');
        }

        $remaining = $invoiceDiscount;
        foreach ($eligible as $position => $key) {
            $lineValue = $lines[$key]['gross']->minus($lines[$key]['discount']);
            $share = $position === array_key_last($eligible)
                ? $remaining
                : Decimal::money($invoiceDiscount->multipliedBy($lineValue)->dividedBy($base, 6, RoundingMode::HalfUp));
            $lines[$key]['discount'] = $lines[$key]['discount']->plus($share);
            $remaining = $remaining->minus($share);
        }
    }
}
