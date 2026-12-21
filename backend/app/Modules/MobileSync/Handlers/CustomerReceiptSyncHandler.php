<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
use App\Modules\MobileSync\Services\SyncTenderResolver;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Models\SalesInvoice;

/**
 * Creates, posts and allocates a collection made by a representative. Invoices may be
 * referenced by server ULID or by the client_transaction_id that created them offline.
 */
class CustomerReceiptSyncHandler implements SyncHandler
{
    public function __construct(
        private readonly CustomerReceiptService $receipts,
        private readonly CustomerVisibility $customers,
        private readonly SyncTenderResolver $tenders,
    ) {}

    public function type(): string
    {
        return 'customer_receipt';
    }

    public function requiredPermission(): string
    {
        return 'collections.receipts.create';
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'string', 'exists:customers,ulid'],
            'receipt_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'opening_balance_amount' => ['nullable', 'decimal:0,2', 'gt:0'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.invoice' => ['required', 'string', 'size:26'],
            'allocations.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
        ] + SyncTenderResolver::rules();
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $customer = Customer::query()->where('ulid', $payload['customer_id'])->firstOrFail();
        if (! $this->customers->canSee($context->user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_ASSIGNED', "Customer {$customer->code} is not assigned to your sales representative.", status: 403);
        }
        $tenders = $this->tenders->resolve($payload['payments'], $context->salesRepresentativeId);

        $receipt = $this->receipts->create([
            'branch_id' => $customer->branch_id,
            'customer_id' => $customer->id,
            'receipt_date' => $payload['receipt_date'],
            'sales_representative_id' => $context->salesRepresentativeId,
            'origin' => 'mobile',
            'client_reference' => $clientTransactionId,
            'mobile_device_id' => $context->device->id,
            'notes' => $payload['notes'] ?? null,
            'payments' => $tenders,
        ]);

        if ($receipt->status === DocumentStatus::Draft) {
            $receipt = $this->receipts->post($receipt);

            $allocations = [];
            foreach ($payload['allocations'] ?? [] as $allocation) {
                $invoiceId = SalesInvoice::query()
                    ->where(fn ($query) => $query->where('ulid', $allocation['invoice'])->orWhere('client_reference', $allocation['invoice']))
                    ->value('id');
                if ($invoiceId === null) {
                    throw new BusinessRuleException('INVOICE_NOT_FOUND', "Invoice {$allocation['invoice']} is not known to the server.");
                }
                $allocations[(int) $invoiceId] = $allocation['amount'];
            }
            $receipt = $this->receipts->allocate($receipt, $allocations);

            if (! empty($payload['opening_balance_amount'])) {
                $receipt = $this->receipts->allocateToOpeningBalance($receipt, $payload['opening_balance_amount']);
            }
        }

        return new SyncResult('customer_receipt', (int) $receipt->id, $receipt->receipt_number, $receipt->ulid);
    }
}
