<?php

namespace App\Modules\Collections\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Collections\Services\ReceiptVisibility;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Models\User;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @tags Collections - Customer Receipts
 */
class CustomerReceiptController extends Controller
{
    public function __construct(
        private readonly CustomerReceiptService $receipts,
        private readonly ReceiptVisibility $visibility,
    ) {}

    /**
     * Create and post a receipt, then allocate it to invoices (explicitly or oldest-first).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'receipt_date' => ['required', 'date_format:Y-m-d'],
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payments' => ['required', 'array', 'min:1', 'max:20'],
            'payments.*.payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'payments.*.cash_bank_account_id' => ['required', 'integer', 'exists:cash_bank_accounts,id'],
            'payments.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
            'payments.*.cheque_id' => ['nullable', 'integer', 'exists:cheques,id'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
            'auto_allocate' => ['nullable', 'boolean'],
            'allocations' => ['nullable', 'array', 'max:200'],
            'allocations.*.sales_invoice_id' => ['required', 'string', 'exists:sales_invoices,ulid'],
            'allocations.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
        ]);

        $receipt = DB::transaction(function () use ($validated): CustomerReceipt {
            $receipt = $this->receipts->post($this->receipts->create($validated + ['origin' => 'web']));

            if (! empty($validated['allocations'])) {
                $ids = SalesInvoice::query()->whereIn('ulid', array_column($validated['allocations'], 'sales_invoice_id'))->pluck('id', 'ulid');
                $plan = [];
                foreach ($validated['allocations'] as $allocation) {
                    $plan[(int) $ids[$allocation['sales_invoice_id']]] = $allocation['amount'];
                }

                return $this->receipts->allocate($receipt, $plan);
            }

            return ($validated['auto_allocate'] ?? false) ? $this->receipts->autoAllocate($receipt) : $receipt;
        });

        return ApiResponse::success($this->present($receipt), 201);
    }

    public function show(Request $request, CustomerReceipt $customerReceipt): JsonResponse
    {
        $this->ensureVisible($request, $customerReceipt);

        return ApiResponse::success($this->present($customerReceipt));
    }

    public function reverse(Request $request, CustomerReceipt $customerReceipt): JsonResponse
    {
        $this->ensureVisible($request, $customerReceipt);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->receipts->reverse($customerReceipt, $validated['reason'])));
    }

    /**
     * Out-of-scope receipts answer 404 so another representative's receipt ids cannot be probed.
     */
    private function ensureVisible(Request $request, CustomerReceipt $receipt): void
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->visibility->canSee($user, $receipt)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CustomerReceipt $receipt): array
    {
        $receipt->load(['customer', 'payments', 'allocations.invoice']);

        return [
            'id' => $receipt->ulid,
            'receipt_number' => $receipt->receipt_number,
            'receipt_date' => $receipt->receipt_date->toDateString(),
            'customer' => ['id' => $receipt->customer->ulid, 'code' => $receipt->customer->code, 'name' => $receipt->customer->name],
            'status' => $receipt->status->value,
            'origin' => $receipt->origin,
            'total_amount' => (string) $receipt->total_amount,
            'allocated_amount' => (string) $receipt->allocated_amount,
            'unallocated_amount' => (string) $receipt->unallocated_amount,
            'payments' => $receipt->payments->map(fn ($p): array => ['amount' => (string) $p->amount, 'reference' => $p->reference]),
            'allocations' => $receipt->allocations->map(fn ($a): array => [
                'invoice_number' => $a->invoice->invoice_number, 'amount' => (string) $a->amount, 'status' => $a->status,
            ]),
        ];
    }
}
