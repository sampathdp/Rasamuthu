<?php

namespace App\Modules\Banking\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Banking\Models\Cheque;
use App\Modules\Banking\Services\ChequeService;
use App\Modules\Collections\Models\CustomerReceiptPayment;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicReference;
use App\Modules\MasterData\Models\Bank;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\Purchasing\Models\SupplierPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * @tags Banking - Cheque Register
 */
class ChequeController extends Controller
{
    private const RELATIONS = ['bank', 'customer', 'supplier', 'custodyAccount', 'depositedToAccount', 'issuedFromAccount', 'bankDeposit'];

    public function __construct(private readonly ChequeService $cheques) {}

    /**
     * List cheques. "search" matches the cheque number, drawer, customer and supplier.
     * "due_to" keeps cheques dated on or before that day (post-dated cheques that are due).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['cheque_date', 'amount', 'cheque_number', 'created_at'], [
            'direction' => ['nullable', Rule::in([Cheque::RECEIVED, Cheque::ISSUED])],
            'status' => ['nullable', Rule::in([Cheque::IN_HAND, Cheque::DEPOSITED, Cheque::CLEARED, Cheque::RETURNED, 'issued', Cheque::CANCELLED])],
            'customer_id' => ['nullable', 'string', 'size:26'],
            'supplier_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'due_to' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = Cheque::query()->with(self::RELATIONS)
            ->when($validated['direction'] ?? null, fn ($q, string $v) => $q->where('direction', $v))
            ->when($validated['status'] ?? null, fn ($q, string $v) => $q->where('status', $v))
            ->when($validated['customer_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('customer', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['supplier_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('supplier', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['date_from'] ?? null, fn ($q, string $d) => $q->where('cheque_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, string $d) => $q->where('cheque_date', '<=', $d))
            ->when($validated['due_to'] ?? null, fn ($q, string $d) => $q->where('cheque_date', '<=', $d));

        if (filled($validated['search'] ?? null)) {
            $term = '%'.addcslashes(trim($validated['search']), '\\%_').'%';
            $query->where(fn ($q) => $q->where('cheque_number', 'like', $term)->orWhere('drawer_name', 'like', $term)
                ->orWhereHas('customer', fn ($r) => $r->where('name', 'like', $term)->orWhere('code', 'like', $term))
                ->orWhereHas('supplier', fn ($r) => $r->where('name', 'like', $term)->orWhere('code', 'like', $term)));
        }
        ListQuery::sort($query, $validated['sort'] ?? null, '-cheque_date');
        $page = $query->paginate(ListQuery::perPage($validated));
        $sources = $this->sources(collect($page->items()));

        return ApiResponse::success(
            collect($page->items())->map(fn (Cheque $c): array => $this->present($c, $sources[$c->id] ?? null)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    public function show(Cheque $cheque): JsonResponse
    {
        $cheque->load(self::RELATIONS);

        return ApiResponse::success($this->present($cheque, $this->sources(collect([$cheque]))[$cheque->id] ?? null));
    }

    /** Banks for the cheque's drawer bank. */
    public function banks(): JsonResponse
    {
        return ApiResponse::success(Bank::query()->where('is_active', true)->orderBy('name')->get()->map(fn (Bank $b): array => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name]));
    }

    /** Bank accounts a cheque can be deposited into. */
    public function depositAccounts(): JsonResponse
    {
        return ApiResponse::success(CashBankAccount::query()->where('is_active', true)->where('account_kind', 'bank')->orderBy('code')->get()->map(fn (CashBankAccount $a): array => ['id' => $a->ulid, 'code' => $a->code, 'name' => $a->name]));
    }

    /** Deposits cheques that are in hand into a bank account, on one deposit slip. */
    public function deposit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cheque_ids' => ['required', 'array', 'min:1', 'max:200'],
            'cheque_ids.*' => ['required', 'string', 'size:26', 'distinct', 'exists:cheques,ulid'],
            'bank_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'deposit_date' => ['required', 'date_format:Y-m-d'],
            'slip_number' => ['nullable', 'string', 'max:60'],
        ]);

        $deposit = $this->cheques->deposit(
            Cheque::query()->whereIn('ulid', $validated['cheque_ids'])->pluck('id')->all(),
            (int) CashBankAccount::query()->where('ulid', $validated['bank_account_id'])->value('id'),
            $validated['deposit_date'],
            $validated['slip_number'] ?? null,
        );

        return ApiResponse::success([
            'id' => $deposit->ulid,
            'deposit_number' => $deposit->deposit_number,
            'deposit_date' => $deposit->deposit_date->toDateString(),
            'slip_number' => $deposit->slip_number,
            'total_amount' => (string) $deposit->total_amount,
            'cheque_count' => $deposit->items()->count(),
        ], 201);
    }

    public function clear(Request $request, Cheque $cheque): JsonResponse
    {
        $validated = $request->validate(['cleared_on' => ['required', 'date_format:Y-m-d']]);

        return $this->respond($this->cheques->clear($cheque, $validated['cleared_on']));
    }

    public function returnCheque(Request $request, Cheque $cheque): JsonResponse
    {
        $validated = $request->validate(['returned_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:255']]);

        return $this->respond($this->cheques->returnCheque($cheque, $validated['returned_on'], $validated['reason']));
    }

    public function cancel(Request $request, Cheque $cheque): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->respond($this->cheques->cancelIssued($cheque, $validated['reason']));
    }

    private function respond(Cheque $cheque): JsonResponse
    {
        $cheque->load(self::RELATIONS);

        return ApiResponse::success($this->present($cheque, $this->sources(collect([$cheque]))[$cheque->id] ?? null));
    }

    /**
     * The receipt or supplier payment each cheque belongs to, keyed by cheque id.
     *
     * @param  Collection<int, Cheque>  $cheques
     * @return array<int, array{type: string, id: string, number: string}>
     */
    private function sources($cheques): array
    {
        $out = [];
        $ids = $cheques->pluck('id');
        foreach (CustomerReceiptPayment::query()->with('receipt')->whereIn('cheque_id', $ids)->get() as $tender) {
            $out[$tender->cheque_id] = ['type' => 'customer_receipt', 'id' => $tender->receipt->ulid, 'number' => $tender->receipt->receipt_number];
        }
        foreach (SupplierPayment::query()->whereIn('cheque_id', $ids)->get() as $payment) {
            $out[$payment->cheque_id] = ['type' => 'supplier_payment', 'id' => $payment->ulid, 'number' => $payment->payment_number];
        }

        return $out;
    }

    /**
     * @param  array{type: string, id: string, number: string}|null  $source
     * @return array<string, mixed>
     */
    private function present(Cheque $cheque, ?array $source): array
    {
        return [
            'id' => $cheque->ulid,
            'direction' => $cheque->direction,
            'cheque_number' => $cheque->cheque_number,
            'bank' => $cheque->bank ? ['id' => $cheque->bank->id, 'code' => $cheque->bank->code, 'name' => $cheque->bank->name] : null,
            'cheque_date' => $cheque->cheque_date->toDateString(),
            'received_on' => $cheque->received_on?->toDateString(),
            'amount' => (string) $cheque->amount,
            'drawer_name' => $cheque->drawer_name,
            'customer' => PublicReference::of($cheque->customer),
            'supplier' => PublicReference::of($cheque->supplier),
            'status' => $cheque->status,
            'held_in' => PublicReference::of($cheque->custodyAccount),
            'issued_from' => PublicReference::of($cheque->issuedFromAccount),
            'deposited_to' => PublicReference::of($cheque->depositedToAccount),
            'deposited_on' => $cheque->deposited_on?->toDateString(),
            'deposit_number' => $cheque->bankDeposit?->deposit_number,
            'slip_number' => $cheque->bankDeposit?->slip_number,
            'cleared_on' => $cheque->cleared_on?->toDateString(),
            'returned_on' => $cheque->returned_on?->toDateString(),
            'return_reason' => $cheque->return_reason,
            'source' => $source,
        ];
    }
}
