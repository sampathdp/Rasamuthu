<?php

namespace App\Modules\Collections\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Models\CustomerReceiptAllocation;
use App\Modules\Collections\Models\CustomerReceiptPayment;
use App\Modules\Collections\Services\CollectionAccountPolicy;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Collections\Services\ReceiptVisibility;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @tags Collections - Customer Receipts
 */
class CustomerReceiptController extends Controller
{
    public function __construct(
        private readonly CustomerReceiptService $receipts,
        private readonly ReceiptVisibility $visibility,
        private readonly CustomerVisibility $customers,
        private readonly CollectionAccountPolicy $accountPolicy,
    ) {}

    /**
     * List receipts, newest first. Representatives without `collections.receipts.view_all`
     * see only their own. `search` matches the receipt number or the customer's code or name.
     * `sales_invoice_id` keeps the receipts allocated to that invoice, such as the receipt that
     * paid a cash sale, so the mobile app can print its payment slip.
     */
    public function index(Request $request): JsonResponse
    {
        PublicIdInput::toInternalIds($request, ['customer_id' => 'customers', 'sales_representative_id' => 'sales_representatives', 'sales_invoice_id' => 'sales_invoices']);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'customer_id' => ['nullable', 'integer'],
            'sales_representative_id' => ['nullable', 'integer'],
            'sales_invoice_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:draft,posted,reversed'],
            'origin' => ['nullable', 'in:web,mobile,api,import'],
            'search' => ['nullable', 'string', 'max:60'],
            'sort' => ['nullable', 'in:receipt_date,-receipt_date,total_amount,-total_amount,receipt_number,-receipt_number'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = CustomerReceipt::query()->with(['customer', 'salesRepresentative']);
        $this->visibility->apply($query, $this->user($request));
        $sort = $validated['sort'] ?? '-receipt_date';
        $search = isset($validated['search']) ? addcslashes(trim($validated['search']), '\\%_') : null;

        $page = $query
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('receipt_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('receipt_date', '<=', $d))
            ->when($validated['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($validated['sales_representative_id'] ?? null, fn ($q, $id) => $q->where('sales_representative_id', $id))
            ->when($validated['sales_invoice_id'] ?? null, fn ($q, $id) => $q->whereHas('allocations', fn ($a) => $a->where('sales_invoice_id', $id)))
            ->when($validated['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($validated['origin'] ?? null, fn ($q, $o) => $q->where('origin', $o))
            ->when($search, fn ($q, string $s) => $q->where(fn ($inner) => $inner
                ->where('receipt_number', 'like', "{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('code', 'like', "{$s}%")->orWhere('name', 'like', "%{$s}%"))))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25);

        return ApiResponse::success(
            collect($page->items())->map(fn (CustomerReceipt $receipt): array => $this->summary($receipt)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /**
     * Active payment methods for receipts. `id` is the method code, which `store` accepts.
     */
    public function paymentMethods(): JsonResponse
    {
        return ApiResponse::success(PaymentMethod::query()->where('is_active', true)->orderBy('id')->get()->map(fn (PaymentMethod $m): array => [
            'id' => $m->code,
            'code' => $m->code,
            'name' => $m->name,
            'method_type' => $m->method_type,
            'requires_reference' => $m->requires_reference,
            'default_cash_bank_account_id' => $m->default_cash_bank_account_id
                ? CashBankAccount::query()->whereKey($m->default_cash_bank_account_id)->value('ulid')
                : null,
        ]));
    }

    /**
     * Active cash and bank accounts that receipts can be paid into. `is_own_float` marks the
     * signed-in representative's own cash float, the only place their cash and cheques may go.
     */
    public function cashBankAccounts(Request $request): JsonResponse
    {
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($this->user($request));
        $accounts = CashBankAccount::query()->where('is_active', true)->orderBy('code')->get();
        $branches = DB::table('branches')->whereIn('id', $accounts->pluck('branch_id'))->pluck('ulid', 'id');
        $representatives = DB::table('sales_representatives')->whereIn('id', $accounts->pluck('sales_representative_id')->filter())->get(['id', 'ulid', 'code', 'name'])->keyBy('id');

        return ApiResponse::success($accounts->map(fn (CashBankAccount $a): array => [
            'id' => $a->ulid,
            'code' => $a->code,
            'name' => $a->name,
            'account_kind' => $a->account_kind,
            'branch_id' => $branches[$a->branch_id] ?? null,
            'sales_representative' => ($rep = $representatives[$a->sales_representative_id] ?? null) ? ['id' => $rep->ulid, 'code' => $rep->code, 'name' => $rep->name] : null,
            'is_own_float' => $ownRepresentativeId !== null && $ownRepresentativeId !== 0 && (int) $a->sales_representative_id === $ownRepresentativeId,
        ])->values());
    }

    /**
     * Create and post a receipt, then allocate it to invoices (explicitly or oldest-first).
     *
     * References accept public ULIDs or internal ids; `payments.*.payment_method_id` also
     * accepts the method code. A representative-linked user without `view_all` records
     * receipts only for themselves and their assigned customers.
     */
    public function store(Request $request): JsonResponse
    {
        PublicIdInput::toInternalIds($request, [
            'branch_id' => 'branches',
            'customer_id' => 'customers',
            'sales_representative_id' => 'sales_representatives',
            'payments.*.cash_bank_account_id' => 'cash_bank_accounts',
        ]);
        $this->paymentMethodCodesToIds($request);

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
            'payments.*.cheque_date' => ['nullable', 'date_format:Y-m-d'],
            'payments.*.bank_id' => ['nullable', 'integer', 'exists:banks,id'],
            'payments.*.drawer_name' => ['nullable', 'string', 'max:150'],
            'auto_allocate' => ['nullable', 'boolean'],
            'allocations' => ['nullable', 'array', 'max:200'],
            'allocations.*.sales_invoice_id' => ['required', 'string', 'exists:sales_invoices,ulid'],
            'allocations.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
        ]);
        $validated = $this->withOwnRepresentativeScope($this->user($request), $validated);
        $this->checkPayments($validated['payments'], $this->visibility->restrictedRepresentativeId($this->user($request)));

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

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * Out-of-scope receipts answer 404 so another representative's receipt ids cannot be probed.
     */
    private function ensureVisible(Request $request, CustomerReceipt $receipt): void
    {
        if (! $this->visibility->canSee($this->user($request), $receipt)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    /**
     * Replaces payment method codes (e.g. "CASH") with internal ids before validation.
     */
    private function paymentMethodCodesToIds(Request $request): void
    {
        $payments = $request->input('payments');
        if (! is_array($payments)) {
            return;
        }

        $ids = PaymentMethod::query()->pluck('id', 'code');
        foreach ($payments as $index => $payment) {
            $method = is_array($payment) ? ($payment['payment_method_id'] ?? null) : null;
            if (is_string($method) && ! ctype_digit($method) && isset($ids[$method])) {
                $payments[$index]['payment_method_id'] = $ids[$method];
            }
        }
        $request->merge(['payments' => $payments]);
    }

    /**
     * Inactive methods and accounts cannot take new money, methods that need a reference
     * (cheque number, transfer reference) must have one, and a representative collects only
     * into the accounts CollectionAccountPolicy allows (decision BD-12).
     *
     * @param  array<int, array<string, mixed>>  $payments
     * @param  int|null  $representativeId  null or 0 for office users
     */
    private function checkPayments(array $payments, ?int $representativeId): void
    {
        $methods = PaymentMethod::query()->whereIn('id', array_column($payments, 'payment_method_id'))->get()->keyBy('id');
        $accounts = CashBankAccount::query()->whereIn('id', array_column($payments, 'cash_bank_account_id'))->get()->keyBy('id');
        $errors = [];

        foreach ($payments as $index => $payment) {
            $method = $methods[(int) $payment['payment_method_id']];
            $account = $accounts[(int) $payment['cash_bank_account_id']];
            if (! $method->is_active) {
                $errors["payments.{$index}.payment_method_id"] = "{$method->name} is no longer accepted.";
            }
            if (! $account->is_active) {
                $errors["payments.{$index}.cash_bank_account_id"] = "Account {$account->code} is inactive.";
            }
            if ($method->requires_reference && trim((string) ($payment['reference'] ?? '')) === '') {
                $errors["payments.{$index}.reference"] = "Enter the reference for the {$method->name} payment.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($payments as $payment) {
            $this->accountPolicy->assertAllowed($representativeId, $methods[(int) $payment['payment_method_id']], $accounts[(int) $payment['cash_bank_account_id']]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withOwnRepresentativeScope(User $user, array $data): array
    {
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($user);
        if ($ownRepresentativeId === null || $ownRepresentativeId === 0) {
            return $data;
        }

        if (isset($data['sales_representative_id']) && (int) $data['sales_representative_id'] !== $ownRepresentativeId) {
            throw new BusinessRuleException('FORBIDDEN', 'You can only record receipts for your own sales representative.', status: 403);
        }
        $customer = Customer::query()->findOrFail($data['customer_id']);
        if (! $this->customers->canSee($user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_ASSIGNED', "Customer {$customer->code} is not assigned to your sales representative.", status: 403);
        }

        return ['sales_representative_id' => $ownRepresentativeId] + $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(CustomerReceipt $receipt): array
    {
        return [
            'id' => $receipt->ulid,
            'receipt_number' => $receipt->receipt_number,
            'receipt_date' => $receipt->receipt_date->toDateString(),
            'customer' => ['id' => $receipt->customer->ulid, 'code' => $receipt->customer->code, 'name' => $receipt->customer->name],
            'sales_representative' => $receipt->salesRepresentative
                ? ['id' => $receipt->salesRepresentative->ulid, 'code' => $receipt->salesRepresentative->code, 'name' => $receipt->salesRepresentative->name]
                : null,
            'status' => $receipt->status->value,
            'origin' => $receipt->origin,
            'total_amount' => (string) $receipt->total_amount,
            'allocated_amount' => (string) $receipt->allocated_amount,
            'unallocated_amount' => (string) $receipt->unallocated_amount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CustomerReceipt $receipt): array
    {
        $receipt->load(['customer', 'salesRepresentative', 'branch', 'payments.paymentMethod', 'payments.cashBankAccount', 'allocations.invoice']);

        return $this->summary($receipt) + [
            'branch' => ['id' => $receipt->branch->ulid, 'code' => $receipt->branch->code, 'name' => $receipt->branch->name],
            'notes' => $receipt->notes,
            'posted_at' => $receipt->posted_at?->toIso8601ZuluString(),
            'reversed_at' => $receipt->reversed_at?->toIso8601ZuluString(),
            'reversal_reason' => $receipt->reversal_reason,
            'payments' => $receipt->payments->map(fn (CustomerReceiptPayment $p): array => [
                'amount' => (string) $p->amount,
                'reference' => $p->reference,
                'payment_method' => $p->paymentMethod ? ['id' => $p->paymentMethod->code, 'name' => $p->paymentMethod->name] : null,
                'cash_bank_account' => $p->cashBankAccount ? ['id' => $p->cashBankAccount->ulid, 'code' => $p->cashBankAccount->code, 'name' => $p->cashBankAccount->name] : null,
            ]),
            'allocations' => $receipt->allocations->map(fn (CustomerReceiptAllocation $a): array => [
                'sales_invoice_id' => $a->invoice->ulid,
                'invoice_number' => $a->invoice->invoice_number,
                'invoice_date' => $a->invoice->invoice_date->toDateString(),
                'amount' => (string) $a->amount,
                'status' => $a->status,
            ]),
        ];
    }
}
