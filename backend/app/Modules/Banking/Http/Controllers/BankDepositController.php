<?php

namespace App\Modules\Banking\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Reports\LedgerQuery;
use App\Modules\Banking\Models\BankDeposit;
use App\Modules\Banking\Services\CashDepositService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Models\Attachment;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @tags Banking - Bank Deposits
 */
class BankDepositController extends Controller
{
    private const RELATIONS = ['bankAccount', 'fromAccount', 'attachments'];

    public function __construct(private readonly CashDepositService $deposits) {}

    /** List deposit slips, cash and cheque. "search" matches the deposit and slip numbers. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['deposit_date', 'total_amount', 'deposit_number', 'created_at'], [
            'deposit_type' => ['nullable', Rule::in(['cash', 'cheque'])],
            'status' => ['nullable', Rule::in(['posted', 'reversed'])],
            'bank_account_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = BankDeposit::query()->with(self::RELATIONS)->withCount('items')
            ->when($validated['deposit_type'] ?? null, fn ($q, string $v) => $q->where('deposit_type', $v))
            ->when($validated['status'] ?? null, fn ($q, string $v) => $q->where('status', $v))
            ->when($validated['bank_account_id'] ?? null, fn ($q, string $v) => $q->whereIn('cash_bank_account_id', CashBankAccount::query()->where('ulid', $v)->select('id')))
            ->when($validated['date_from'] ?? null, fn ($q, string $v) => $q->where('deposit_date', '>=', $v))
            ->when($validated['date_to'] ?? null, fn ($q, string $v) => $q->where('deposit_date', '<=', $v));
        ListQuery::search($query, $validated['search'] ?? null, ['deposit_number', 'slip_number']);
        ListQuery::sort($query, $validated['sort'] ?? null, '-deposit_date');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (BankDeposit $d): array => $this->present($d)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    public function show(BankDeposit $deposit): JsonResponse
    {
        return ApiResponse::success($this->present($deposit->load(self::RELATIONS)->loadCount('items')));
    }

    /** Cash accounts to deposit from (with the cash they hold today) and bank accounts to deposit into. */
    public function options(): JsonResponse
    {
        $today = now()->toDateString();
        $accounts = CashBankAccount::query()->where('is_active', true)->orderBy('code')->get();

        return ApiResponse::success([
            'cash_accounts' => $accounts->where('account_kind', 'cash')->values()->map(fn (CashBankAccount $a): array => [
                'id' => $a->ulid, 'code' => $a->code, 'name' => $a->name, 'branch_id' => $a->branch_id,
                'balance' => number_format((float) LedgerQuery::lines((int) $a->branch_id)->where('l.account_id', $a->gl_account_id)->where('l.entry_date', '<=', $today)->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS net')->value('net'), 2, '.', ''),
            ]),
            'bank_accounts' => $accounts->where('account_kind', 'bank')->values()->map(fn (CashBankAccount $a): array => ['id' => $a->ulid, 'code' => $a->code, 'name' => $a->name, 'branch_id' => $a->branch_id]),
        ]);
    }

    /** Deposit cash into a bank account. Send as multipart form data to include "slip_image" (JPG, PNG, WEBP or PDF, up to 5 MB). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'bank_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'deposit_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'slip_number' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:500'],
            'slip_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        $deposit = $this->deposits->deposit(
            (int) CashBankAccount::query()->where('ulid', $validated['from_account_id'])->value('id'),
            (int) CashBankAccount::query()->where('ulid', $validated['bank_account_id'])->value('id'),
            $validated['deposit_date'],
            (string) $validated['amount'],
            $validated['slip_number'] ?? null,
            $validated['notes'] ?? null,
            $request->file('slip_image'),
        );

        return ApiResponse::success($this->present($deposit->load(self::RELATIONS)->loadCount('items')), 201);
    }

    /** Attach the bank's slip photo to a deposit that was recorded without one. */
    public function attachSlip(Request $request, BankDeposit $deposit): JsonResponse
    {
        $request->validate(['slip_image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120']]);
        $this->deposits->attachSlip($deposit, $request->file('slip_image'));

        return ApiResponse::success($this->present($deposit->load(self::RELATIONS)->loadCount('items')), 201);
    }

    /** Streams one slip image or PDF to the browser. */
    public function slip(BankDeposit $deposit, Attachment $attachment): StreamedResponse
    {
        if ($attachment->attachable_type !== $deposit->getMorphClass() || (int) $attachment->attachable_id !== (int) $deposit->id) {
            throw new BusinessRuleException('ATTACHMENT_NOT_FOUND', 'That file does not belong to this deposit.', status: 404);
        }

        return Storage::disk($attachment->disk)->response($attachment->path, $attachment->original_name, ['Content-Type' => $attachment->mime_type]);
    }

    public function reverse(Request $request, BankDeposit $deposit): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->deposits->reverse($deposit, $validated['reason'])->load(self::RELATIONS)->loadCount('items')));
    }

    /** @return array<string, mixed> */
    private function present(BankDeposit $d): array
    {
        $slips = $d->attachments->sortByDesc('id')->values();

        return [
            'id' => $d->ulid,
            'deposit_number' => $d->deposit_number,
            'deposit_type' => $d->deposit_type,
            'deposit_date' => $d->deposit_date->toDateString(),
            'amount' => (string) $d->total_amount,
            'slip_number' => $d->slip_number,
            'notes' => $d->notes,
            'status' => $d->status,
            'from_account' => $d->fromAccount ? PublicReference::of($d->fromAccount) : null,
            'bank_account' => $d->bankAccount ? PublicReference::of($d->bankAccount) : null,
            'cheque_count' => (int) ($d->items_count ?? 0),
            'slips' => $slips->map(fn (Attachment $a): array => ['id' => $a->ulid, 'name' => $a->original_name, 'mime_type' => $a->mime_type, 'size_bytes' => (int) $a->size_bytes])->all(),
            'reversed_at' => $d->reversed_at?->toIso8601String(),
            'reversal_reason' => $d->reversal_reason,
        ];
    }
}
