<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @tags Purchasing - Supplier Payments
 */
class SupplierPaymentController extends Controller
{
    private const RELATIONS = ['supplier', 'paymentMethod', 'cashBankAccount', 'allocations.invoice'];

    public function __construct(private readonly SupplierPaymentService $payments) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['payment_date', 'payment_number', 'amount'], [
            'status' => ['nullable', Rule::in(['draft', 'posted', 'reversed'])],
            'supplier_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = SupplierPayment::query()->with(['supplier', 'paymentMethod', 'cashBankAccount'])
            ->when($validated['status'] ?? null, fn ($q, string $v) => $q->where('status', $v))
            ->when($validated['supplier_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('supplier', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['date_from'] ?? null, fn ($q, string $d) => $q->where('payment_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, string $d) => $q->where('payment_date', '<=', $d));

        ListQuery::search($query, $validated['search'] ?? null, ['payment_number', 'reference']);
        ListQuery::sort($query, $validated['sort'] ?? null, '-payment_date');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (SupplierPayment $p): array => $this->present($p, false)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /** Active payment methods and the cash/bank accounts a supplier can be paid from (no rep floats). */
    public function options(): JsonResponse
    {
        return ApiResponse::success([
            'payment_methods' => PaymentMethod::query()->where('is_active', true)->orderBy('id')->get()->map(fn (PaymentMethod $m): array => [
                'id' => $m->code, 'code' => $m->code, 'name' => $m->name, 'method_type' => $m->method_type, 'requires_reference' => (bool) $m->requires_reference,
            ])->values(),
            'cash_bank_accounts' => CashBankAccount::query()->where('is_active', true)->whereNull('sales_representative_id')->orderBy('code')->get()->map(fn (CashBankAccount $a): array => [
                'id' => $a->ulid, 'code' => $a->code, 'name' => $a->name, 'account_kind' => $a->account_kind,
            ])->values(),
        ]);
    }

    /**
     * Records and posts a payment, then allocates it to invoices: explicit "allocations", or
     * oldest due first with "auto_allocate". Money left over stays as a supplier advance.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'string', 'size:26', Rule::exists('suppliers', 'ulid')->whereNull('deleted_at')],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'payment_method_id' => ['required', 'string', 'exists:payment_methods,code'],
            'cash_bank_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'amount' => ['required', 'decimal:0,2', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:100'],
            'cheque_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'auto_allocate' => ['nullable', 'boolean'],
            'allocations' => ['nullable', 'array', 'max:200'],
            'allocations.*.purchase_invoice_id' => ['required', 'string', 'size:26', 'exists:purchase_invoices,ulid'],
            'allocations.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
        ]);

        $payment = DB::transaction(function () use ($validated): SupplierPayment {
            $payment = $this->payments->post($this->payments->create([
                'supplier_id' => (int) Supplier::query()->where('ulid', $validated['supplier_id'])->value('id'),
                'payment_date' => $validated['payment_date'],
                'payment_method_id' => (int) PaymentMethod::query()->where('code', $validated['payment_method_id'])->value('id'),
                'cash_bank_account_id' => (int) CashBankAccount::query()->where('ulid', $validated['cash_bank_account_id'])->value('id'),
                'amount' => $validated['amount'],
                'reference' => $validated['reference'] ?? null,
                'cheque_date' => $validated['cheque_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]));

            if (! empty($validated['allocations'])) {
                return $this->payments->allocate($payment, $this->plan($validated['allocations']));
            }

            return ($validated['auto_allocate'] ?? false) ? $this->payments->autoAllocate($payment) : $payment;
        });

        return ApiResponse::success($this->present($payment->load(self::RELATIONS)), 201);
    }

    public function show(SupplierPayment $supplierPayment): JsonResponse
    {
        return ApiResponse::success($this->present($supplierPayment->load(self::RELATIONS)));
    }

    /** Allocates the unallocated part of a posted payment to invoices of the same supplier. */
    public function allocate(Request $request, SupplierPayment $supplierPayment): JsonResponse
    {
        $validated = $request->validate([
            'allocations' => ['required', 'array', 'min:1', 'max:200'],
            'allocations.*.purchase_invoice_id' => ['required', 'string', 'size:26', 'exists:purchase_invoices,ulid'],
            'allocations.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
        ]);

        return ApiResponse::success($this->present($this->payments->allocate($supplierPayment, $this->plan($validated['allocations']))->load(self::RELATIONS)));
    }

    public function reverse(Request $request, SupplierPayment $supplierPayment): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->payments->reverse($supplierPayment, $validated['reason'])->load(self::RELATIONS)));
    }

    /**
     * @param  array<int, array{purchase_invoice_id: string, amount: string}>  $rows
     * @return array<int, string> purchase_invoice_id => amount
     */
    private function plan(array $rows): array
    {
        $ids = PurchaseInvoice::query()->whereIn('ulid', array_column($rows, 'purchase_invoice_id'))->pluck('id', 'ulid');
        $plan = [];
        foreach ($rows as $row) {
            $id = (int) $ids[$row['purchase_invoice_id']];
            $plan[$id] = (string) Decimal::money(Decimal::of($plan[$id] ?? '0')->plus($row['amount']));
        }

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SupplierPayment $payment, bool $withAllocations = true): array
    {
        $row = [
            'id' => $payment->ulid,
            'payment_number' => $payment->payment_number,
            'supplier' => PublicReference::of($payment->supplier),
            'payment_date' => $payment->payment_date->toDateString(),
            'payment_method' => $payment->paymentMethod ? ['code' => $payment->paymentMethod->code, 'name' => $payment->paymentMethod->name] : null,
            'cash_bank_account' => PublicReference::of($payment->cashBankAccount),
            'amount' => (string) $payment->amount,
            'allocated_amount' => (string) $payment->allocated_amount,
            'unallocated_amount' => (string) $payment->unallocated_amount,
            'reference' => $payment->reference,
            'status' => $payment->status->value,
            'notes' => $payment->notes,
            'posted_at' => $payment->posted_at?->toIso8601ZuluString(),
            'reversal_reason' => $payment->reversal_reason,
        ];

        if ($withAllocations) {
            $row['allocations'] = $payment->allocations->where('status', 'active')->map(fn (SupplierPaymentAllocation $a): array => [
                'purchase_invoice_id' => $a->invoice->ulid,
                'invoice_number' => $a->invoice->invoice_number,
                'supplier_invoice_number' => $a->invoice->supplier_invoice_number,
                'amount' => (string) $a->amount,
            ])->values();
        }

        return $row;
    }
}
