<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
use App\Modules\MobileSync\Services\InvoiceNumberBlockService;
use App\Modules\MobileSync\Services\SyncTenderResolver;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Models\FreeIssueScheme;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Warehouses\Models\Warehouse;

/**
 * Creates and posts a sales invoice captured offline. Discount limits, tax and totals are
 * recalculated by SalesInvoiceService; client amounts are ignored.
 *
 * A line's "unit_price" that is a batch price or list price the phone holds is charged as printed.
 * Any other value is used only when the user holds "sales.prices.override", and never below the
 * product's minimum price; for anyone else it is ignored and the configured price is charged, so an invoice captured offline is never rejected just for carrying a price.
 *
 * The customer must be assigned to the uploading representative. A free line earned under a
 * product's free-issue rule names it ("free_issue_scheme_code") and is accepted only when the
 * paid lines earn it; the server never adds one, so the invoice matches the printed receipt.
 * Any other free line needs "sales.free_issue.create" (a representative cannot give goods away
 * at zero price by flag).
 *
 * A credit sale may carry part payments ("payments": cash, cheque, bank transfer). They need
 * "collections.receipts.create" and are recorded as one receipt, allocated to the invoice in
 * the same transaction that posts it. Money above the balance stays on the customer's account.
 */
class SalesInvoiceSyncHandler implements SyncHandler
{
    public function __construct(
        private readonly SalesInvoiceService $invoices,
        private readonly CustomerVisibility $customers,
        private readonly InventoryVisibility $stock,
        private readonly InvoiceNumberBlockService $numberBlocks,
        private readonly SalesReturnService $returns,
        private readonly CustomerReceiptService $receipts,
        private readonly SyncTenderResolver $tenders,
    ) {}

    public function type(): string
    {
        return 'sales_invoice';
    }

    public function requiredPermission(): string
    {
        return 'sales.invoices.create';
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'string', 'exists:customers,ulid'],
            'warehouse_id' => ['required', 'string', 'exists:warehouses,ulid'],
            'sale_type' => ['required', 'in:cash,credit'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'invoice_discount_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'invoice_number' => ['nullable', 'string', 'max:40'],
            'returns' => ['nullable', 'array', 'max:200'],
            'returns.*.product_id' => ['required', 'string', 'size:26'],
            'returns.*.unit_code' => ['required', 'string', 'max:20'],
            'returns.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'returns.*.unit_price' => ['nullable', 'decimal:0,4', 'gt:0'],
            'returns.*.stock_condition' => ['required', 'in:sellable,damaged,expired'],
            'payments' => ['nullable', 'array', 'max:10'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'string', 'exists:products,ulid'],
            'items.*.unit_code' => ['required', 'string', 'exists:units_of_measure,code'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.discount_percent' => ['nullable', 'decimal:0,4', 'between:0,100'],
            'items.*.is_free_issue' => ['nullable', 'boolean'],
            'items.*.free_issue_scheme_code' => ['nullable', 'string', 'max:30', 'exists:free_issue_schemes,code'],
            'items.*.unit_price' => ['nullable', 'decimal:0,4', 'gt:0', 'max:99999999999999'],
        ] + SyncTenderResolver::rules();
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $customer = Customer::query()->where('ulid', $payload['customer_id'])->firstOrFail();
        if (! $this->customers->canSee($context->user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_ASSIGNED', "Customer {$customer->code} is not assigned to your sales representative.", status: 403);
        }
        $hasFreeIssue = array_filter($payload['items'], fn (array $item): bool => (bool) ($item['is_free_issue'] ?? false) && empty($item['free_issue_scheme_code'])) !== [];
        if ($hasFreeIssue && ! $context->user->hasPermission('sales.free_issue.create')) {
            throw new BusinessRuleException('FREE_ISSUE_NOT_ALLOWED', 'You are not allowed to issue goods free of charge.', status: 403);
        }

        $returned = $payload['returns'] ?? [];
        if ($returned !== [] && ! $context->user->hasPermission('sales.returns.create')) {
            throw new BusinessRuleException('RETURN_NOT_ALLOWED', 'You are not allowed to record sales returns.', status: 403);
        }

        $payments = $payload['payments'] ?? [];
        if ($payments !== []) {
            if (! $context->user->hasPermission('collections.receipts.create')) {
                throw new BusinessRuleException('PAYMENT_NOT_ALLOWED', 'You are not allowed to collect payments.', status: 403);
            }
            if ($payload['sale_type'] !== 'credit') {
                throw new BusinessRuleException('PAYMENT_ON_CASH_SALE', 'A cash sale is paid in full; part payments belong to credit sales.');
            }
        }
        $tenders = $payments === [] ? [] : $this->tenders->resolve($payments, $context->salesRepresentativeId);

        // An invoice numbered and printed on the phone keeps that number, if it was issued to this
        // representative and no other invoice has it. Without one the server numbers it as before.
        $invoiceNumber = $payload['invoice_number'] ?? null;
        if ($invoiceNumber !== null) {
            $this->numberBlocks->assertReserved($invoiceNumber, (int) $context->salesRepresentativeId);
            if (SalesInvoice::query()->where('invoice_number', $invoiceNumber)->where('client_reference', '!=', $clientTransactionId)->exists()) {
                throw new BusinessRuleException('INVOICE_NUMBER_USED', "Invoice number {$invoiceNumber} is already used by another invoice.", status: 409);
            }
        }

        $canOverridePrice = $context->user->hasPermission('sales.prices.override');

        $warehouse = Warehouse::query()->where('ulid', $payload['warehouse_id'])->firstOrFail();
        $this->stock->assertMaySellFrom($context->user, (int) $warehouse->id);
        $products = Product::query()->whereIn('ulid', array_column($payload['items'], 'product_id'))->pluck('id', 'ulid');
        $units = UnitOfMeasure::query()->whereIn('code', array_column($payload['items'], 'unit_code'))->pluck('id', 'code');

        $schemes = FreeIssueScheme::query()->whereIn('code', array_filter(array_column($payload['items'], 'free_issue_scheme_code')))->pluck('id', 'code');

        $invoice = $this->invoices->createDraft([
            'branch_id' => $warehouse->branch_id,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'sale_type' => $payload['sale_type'],
            'invoice_date' => $payload['invoice_date'],
            'invoice_discount_amount' => $payload['invoice_discount_amount'] ?? 0,
            'sales_representative_id' => $context->salesRepresentativeId,
            'origin' => 'mobile',
            'trust_client_prices' => $canOverridePrice,
            'allow_price_override' => $canOverridePrice,
            'client_reference' => $clientTransactionId,
            'invoice_number' => $invoiceNumber,
            'mobile_device_id' => $context->device->id,
            'latitude' => $payload['latitude'] ?? null,
            'longitude' => $payload['longitude'] ?? null,
            'notes' => $payload['notes'] ?? null,
            'items' => array_map(fn (array $item): array => [
                'product_id' => $products[$item['product_id']],
                'unit_id' => $units[$item['unit_code']],
                'quantity' => $item['quantity'],
                'discount_percent' => $item['discount_percent'] ?? 0,
                'is_free_issue' => (bool) ($item['is_free_issue'] ?? false),
                'free_issue_scheme_id' => isset($item['free_issue_scheme_code']) ? $schemes[$item['free_issue_scheme_code']] : null,
            ] + (isset($item['unit_price']) ? ['printed_price' => $item['unit_price']] : [])
                + ($canOverridePrice && isset($item['unit_price']) ? ['unit_price' => $item['unit_price']] : []), $payload['items']),
        ]);

        if ($invoice->status === DocumentStatus::Draft) {
            // Returned goods come off first, so part payments settle only what is still owed.
            $invoice = $this->invoices->post($invoice, function (SalesInvoice $posted) use ($context, $returned, $tenders, $clientTransactionId): void {
                if ($returned !== []) {
                    $this->returns->createWithoutInvoice($context->user, [
                        'customer' => $posted->customer->ulid,
                        'warehouse_id' => $posted->warehouse->ulid,
                        'return_date' => $posted->invoice_date->toDateString(),
                        'origin' => 'mobile',
                        'client_reference' => $clientTransactionId,
                        'mobile_device_id' => $context->device->id,
                        'items' => $returned,
                    ], $posted);
                }
                if ($tenders !== []) {
                    $this->collect($posted, $tenders, $context, $clientTransactionId);
                }
            });
        }

        return new SyncResult('sales_invoice', (int) $invoice->id, $invoice->invoice_number, $invoice->ulid);
    }

    /**
     * Records the money paid with a credit sale and allocates it to the invoice.
     *
     * @param  list<array{payment_method_id: int, cash_bank_account_id: int, amount: string, reference: string|null, cheque_date: string|null}>  $tenders
     */
    private function collect(SalesInvoice $invoice, array $tenders, SyncContext $context, string $clientTransactionId): void
    {
        $receipt = $this->receipts->post($this->receipts->create([
            'branch_id' => (int) $invoice->branch_id,
            'customer_id' => (int) $invoice->customer_id,
            'receipt_date' => $invoice->invoice_date->toDateString(),
            'sales_representative_id' => $context->salesRepresentativeId,
            'origin' => 'mobile',
            'client_reference' => $clientTransactionId,
            'mobile_device_id' => $context->device->id,
            'notes' => "Paid with invoice {$invoice->invoice_number}",
            'payments' => $tenders,
        ]));

        $balance = Decimal::of($invoice->fresh()?->balance_due);
        $amount = Decimal::of($receipt->total_amount);
        if ($balance->isLessThan($amount)) {
            $amount = $balance;
        }
        if ($amount->isPositive()) {
            $this->receipts->allocate($receipt, [(int) $invoice->id => (string) $amount]);
        }
    }
}
