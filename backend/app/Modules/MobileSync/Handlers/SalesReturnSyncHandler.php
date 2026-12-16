<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\InvoiceVisibility;
use App\Modules\Sales\Services\SalesReturnService;

/**
 * Posts a customer return recorded by a representative. The invoice may be referenced by server
 * ULID or by the client_transaction_id that created it offline; the return number is assigned
 * by the server.
 */
class SalesReturnSyncHandler implements SyncHandler
{
    public function __construct(
        private readonly SalesReturnService $returns,
        private readonly InvoiceVisibility $visibility,
    ) {}

    public function type(): string
    {
        return 'sales_return';
    }

    public function requiredPermission(): string
    {
        return 'sales.returns.create';
    }

    public function rules(): array
    {
        return [
            // Without an invoice (goods sold before the system), give customer and warehouse_id.
            'invoice' => ['required_without:customer', 'string', 'size:26'],
            'customer' => ['required_without:invoice', 'prohibits:invoice', 'string', 'size:26'],
            'warehouse_id' => ['required_with:customer', 'string', 'size:26'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.line_number' => ['required_with:invoice', 'integer', 'min:1'],
            'items.*.product_id' => ['required_with:customer', 'string', 'size:26'],
            'items.*.unit_code' => ['required_with:customer', 'string', 'max:20'],
            'items.*.unit_price' => ['nullable', 'decimal:0,4', 'gt:0'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.stock_condition' => ['required', 'in:sellable,damaged,expired'],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        if (! isset($payload['invoice'])) {
            $return = $this->returns->createWithoutInvoice($context->user, [
                'origin' => 'mobile',
                'client_reference' => $clientTransactionId,
                'mobile_device_id' => $context->device->id,
            ] + $payload);

            return new SyncResult('sales_return', (int) $return->id, $return->return_number, $return->ulid);
        }

        $invoice = SalesInvoice::query()
            ->where(fn ($query) => $query->where('ulid', $payload['invoice'])->orWhere('client_reference', $payload['invoice']))
            ->first();
        if ($invoice === null) {
            throw new BusinessRuleException('INVOICE_NOT_FOUND', "Invoice {$payload['invoice']} is not known to the server.");
        }
        if (! $this->visibility->canSee($context->user, $invoice)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        $return = $this->returns->createAndPost([
            'invoice_id' => (int) $invoice->id,
            'return_date' => $payload['return_date'],
            'reason' => $payload['reason'] ?? null,
            'origin' => 'mobile',
            'client_reference' => $clientTransactionId,
            'mobile_device_id' => $context->device->id,
            'items' => $payload['items'],
        ]);

        return new SyncResult('sales_return', (int) $return->id, $return->return_number, $return->ulid);
    }
}
