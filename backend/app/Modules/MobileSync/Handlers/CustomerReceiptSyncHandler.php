<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Collections\Services\CollectionAccountPolicy;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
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
        private readonly CollectionAccountPolicy $accountPolicy,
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
            'payments.*.payment_method_code' => ['required', 'string', 'exists:payment_methods,code'],
            'payments.*.cash_bank_account_id' => ['required', 'string', 'exists:cash_bank_accounts,ulid'],
            'payments.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
            'payments.*.cheque_date' => ['nullable', 'date_format:Y-m-d'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.invoice' => ['required', 'string', 'size:26'],
            'allocations.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $customer = Customer::query()->where('ulid', $payload['customer_id'])->firstOrFail();
        if (! $this->customers->canSee($context->user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_ASSIGNED', "Customer {$customer->code} is not assigned to your sales representative.", status: 403);
        }
        $methodModels = PaymentMethod::query()->whereIn('code', array_column($payload['payments'], 'payment_method_code'))->get()->keyBy('code');
        $accountModels = CashBankAccount::query()->whereIn('ulid', array_column($payload['payments'], 'cash_bank_account_id'))->get()->keyBy('ulid');
        foreach ($payload['payments'] as $payment) {
            $this->accountPolicy->assertAllowed($context->salesRepresentativeId, $methodModels[$payment['payment_method_code']], $accountModels[$payment['cash_bank_account_id']]);
        }
        $methods = $methodModels->map(fn (PaymentMethod $m): int => (int) $m->id);
        $accounts = $accountModels->map(fn (CashBankAccount $a): int => (int) $a->id);

        $receipt = $this->receipts->create([
            'branch_id' => $customer->branch_id,
            'customer_id' => $customer->id,
            'receipt_date' => $payload['receipt_date'],
            'sales_representative_id' => $context->salesRepresentativeId,
            'origin' => 'mobile',
            'client_reference' => $clientTransactionId,
            'mobile_device_id' => $context->device->id,
            'notes' => $payload['notes'] ?? null,
            'payments' => array_map(fn (array $payment): array => [
                'payment_method_id' => $methods[$payment['payment_method_code']],
                'cash_bank_account_id' => $accounts[$payment['cash_bank_account_id']],
                'amount' => $payment['amount'],
                'reference' => $payment['reference'] ?? null,
                'cheque_date' => $payment['cheque_date'] ?? null,
            ], $payload['payments']),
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
        }

        return new SyncResult('customer_receipt', (int) $receipt->id, $receipt->receipt_number, $receipt->ulid);
    }
}
