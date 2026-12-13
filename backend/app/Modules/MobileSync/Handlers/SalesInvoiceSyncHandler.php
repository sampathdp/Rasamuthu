<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Warehouses\Models\Warehouse;

/**
 * Creates and posts a sales invoice captured offline. Prices, discounts limits, tax and totals
 * are recalculated by SalesInvoiceService; client amounts are ignored.
 *
 * The customer must be assigned to the uploading representative, and free-issue lines need
 * "sales.free_issue.create" (a representative cannot give goods away at zero price by flag).
 */
class SalesInvoiceSyncHandler implements SyncHandler
{
    public function __construct(
        private readonly SalesInvoiceService $invoices,
        private readonly CustomerVisibility $customers,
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
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'string', 'exists:products,ulid'],
            'items.*.unit_code' => ['required', 'string', 'exists:units_of_measure,code'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.discount_percent' => ['nullable', 'decimal:0,4', 'between:0,100'],
            'items.*.is_free_issue' => ['nullable', 'boolean'],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $customer = Customer::query()->where('ulid', $payload['customer_id'])->firstOrFail();
        if (! $this->customers->canSee($context->user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_ASSIGNED', "Customer {$customer->code} is not assigned to your sales representative.", status: 403);
        }
        $hasFreeIssue = array_filter($payload['items'], fn (array $item): bool => (bool) ($item['is_free_issue'] ?? false)) !== [];
        if ($hasFreeIssue && ! $context->user->hasPermission('sales.free_issue.create')) {
            throw new BusinessRuleException('FREE_ISSUE_NOT_ALLOWED', 'You are not allowed to issue goods free of charge.', status: 403);
        }

        $warehouse = Warehouse::query()->where('ulid', $payload['warehouse_id'])->firstOrFail();
        $products = Product::query()->whereIn('ulid', array_column($payload['items'], 'product_id'))->pluck('id', 'ulid');
        $units = UnitOfMeasure::query()->whereIn('code', array_column($payload['items'], 'unit_code'))->pluck('id', 'code');

        $invoice = $this->invoices->createDraft([
            'branch_id' => $warehouse->branch_id,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'sale_type' => $payload['sale_type'],
            'invoice_date' => $payload['invoice_date'],
            'invoice_discount_amount' => $payload['invoice_discount_amount'] ?? 0,
            'sales_representative_id' => $context->salesRepresentativeId,
            'origin' => 'mobile',
            'client_reference' => $clientTransactionId,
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
            ], $payload['items']),
        ]);

        if ($invoice->status === DocumentStatus::Draft) {
            $invoice = $this->invoices->post($invoice);
        }

        return new SyncResult('sales_invoice', (int) $invoice->id, $invoice->invoice_number, $invoice->ulid);
    }
}
