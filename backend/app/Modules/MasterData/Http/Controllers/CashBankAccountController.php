<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Services\CashBankAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Cash in hand, representative cash floats and bank accounts. References in request bodies
 * are public ULIDs (banks, which have none, by their internal id).
 *
 * @tags Accounting - Cash and Bank Accounts
 */
class CashBankAccountController extends Controller
{
    public function __construct(private readonly CashBankAccountService $accounts) {}

    /**
     * Every account, active or not, with its ledger balance.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'account_kind' => ['nullable', Rule::in(['cash', 'bank'])],
        ]));

        $query = CashBankAccount::query()
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($validated['account_kind'] ?? null, fn ($q, string $kind) => $q->where('account_kind', $kind));
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'account_number']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success($this->present(collect($page->items())), meta: [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /**
     * What the create and edit forms choose from: branches, banks, representatives (and
     * whether each already has an active float), ledger accounts that can still be linked,
     * and the code a new ledger sub-account of each kind would get.
     */
    public function options(): JsonResponse
    {
        $floats = DB::table('cash_bank_accounts')->where('is_active', true)->whereNotNull('sales_representative_id')->pluck('code', 'sales_representative_id');

        return ApiResponse::success([
            'branches' => DB::table('branches')->where('is_active', true)->when(BranchAccess::lockedBranchId(), fn ($q, int $id) => $q->where('id', $id))->orderBy('code')->get(['ulid', 'code', 'name'])
                ->map(fn (object $b): array => ['id' => $b->ulid, 'code' => $b->code, 'name' => $b->name])->values(),
            'banks' => DB::table('banks')->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn (object $b): array => ['id' => (int) $b->id, 'code' => $b->code, 'name' => $b->name])->values(),
            'sales_representatives' => DB::table('sales_representatives')->where('status', 'active')->when(BranchAccess::lockedBranchId(), fn ($q, int $id) => $q->where('branch_id', $id))->orderBy('code')->get(['id', 'ulid', 'code', 'name'])
                ->map(fn (object $r): array => ['id' => $r->ulid, 'code' => $r->code, 'name' => $r->name, 'float_code' => $floats[$r->id] ?? null])->values(),
            'gl_accounts' => DB::table('accounts as a')
                ->join('account_categories as c', 'c.id', '=', 'a.account_category_id')
                ->leftJoin('cash_bank_accounts as cb', 'cb.gl_account_id', '=', 'a.id')
                ->whereNull('cb.id')
                ->where('c.account_type', 'asset')
                ->where('a.is_active', true)
                ->where('a.is_control_account', false)
                ->orderBy('a.code')
                ->get(['a.ulid', 'a.code', 'a.name'])
                ->map(fn (object $a): array => ['id' => $a->ulid, 'code' => $a->code, 'name' => $a->name])->values(),
            'next_gl_codes' => collect(array_keys(CashBankAccountService::GL_RANGES))
                ->mapWithKeys(fn (string $purpose): array => [$purpose => $this->accounts->nextGlCode($purpose)]),
        ]);
    }

    /**
     * Create an account. Without "gl_account_id" a ledger sub-account is created for it
     * (cash under 1010, a representative's float under 1030, a bank under 1100).
     */
    public function store(Request $request): JsonResponse
    {
        $this->mapPublicIds($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Z\-]+$/', 'unique:cash_bank_accounts,code'],
            'name' => ['required', 'string', 'max:150'],
            'account_kind' => ['required', Rule::in(['cash', 'bank'])],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'bank_id' => ['nullable', 'integer', 'exists:banks,id'],
            'bank_branch' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:40', Rule::unique('cash_bank_accounts')->where('bank_id', $request->input('bank_id'))],
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
            'gl_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        $account = $this->accounts->create($validated);

        return ApiResponse::success($this->present(collect([$account]))->first(), 201);
    }

    public function show(CashBankAccount $cashBankAccount): JsonResponse
    {
        return ApiResponse::success($this->present(collect([$cashBankAccount]))->first());
    }

    public function update(Request $request, CashBankAccount $cashBankAccount): JsonResponse
    {
        $this->mapPublicIds($request);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'branch_id' => ['sometimes', 'integer', 'exists:branches,id'],
            'bank_id' => ['sometimes', 'nullable', 'integer', 'exists:banks,id'],
            'bank_branch' => ['sometimes', 'nullable', 'string', 'max:100'],
            'account_number' => ['sometimes', 'nullable', 'string', 'max:40', Rule::unique('cash_bank_accounts')
                ->where('bank_id', $request->input('bank_id', $cashBankAccount->bank_id))->ignore($cashBankAccount->id)],
            'sales_representative_id' => ['sometimes', 'nullable', 'integer', 'exists:sales_representatives,id'],
        ]);

        return ApiResponse::success($this->present(collect([$this->accounts->update($cashBankAccount, $validated)]))->first());
    }

    public function activate(CashBankAccount $cashBankAccount): JsonResponse
    {
        return ApiResponse::success($this->present(collect([$this->accounts->setActive($cashBankAccount, true)]))->first());
    }

    public function deactivate(CashBankAccount $cashBankAccount): JsonResponse
    {
        return ApiResponse::success($this->present(collect([$this->accounts->setActive($cashBankAccount, false)]))->first());
    }

    private function mapPublicIds(Request $request): void
    {
        PublicIdInput::toInternalIds($request, [
            'branch_id' => 'branches',
            'sales_representative_id' => 'sales_representatives',
            'gl_account_id' => 'accounts',
        ]);
    }

    /**
     * @param  Collection<int, CashBankAccount>  $accounts
     * @return Collection<int, array<string, mixed>>
     */
    private function present(Collection $accounts): Collection
    {
        $branches = DB::table('branches')->whereIn('id', $accounts->pluck('branch_id'))->get(['id', 'ulid', 'code', 'name'])->keyBy('id');
        $banks = DB::table('banks')->whereIn('id', $accounts->pluck('bank_id')->filter())->get(['id', 'code', 'name'])->keyBy('id');
        $representatives = DB::table('sales_representatives')->whereIn('id', $accounts->pluck('sales_representative_id')->filter())->get(['id', 'ulid', 'code', 'name'])->keyBy('id');
        $glAccounts = DB::table('accounts')->whereIn('id', $accounts->pluck('gl_account_id'))->get(['id', 'ulid', 'code', 'name'])->keyBy('id');
        $balances = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereIn('e.status', ['posted', 'reversed'])
            ->whereIn('l.account_id', $accounts->pluck('gl_account_id'))
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, COALESCE(SUM(l.debit - l.credit), 0) AS balance')
            ->pluck('balance', 'account_id');

        return $accounts->map(function (CashBankAccount $a) use ($branches, $banks, $representatives, $glAccounts, $balances): array {
            $branch = $branches[$a->branch_id] ?? null;
            $bank = $a->bank_id !== null ? ($banks[$a->bank_id] ?? null) : null;
            $representative = $a->sales_representative_id !== null ? ($representatives[$a->sales_representative_id] ?? null) : null;
            $gl = $glAccounts[$a->gl_account_id] ?? null;

            return [
                'id' => $a->ulid,
                'code' => $a->code,
                'name' => $a->name,
                'account_kind' => $a->account_kind,
                'purpose' => $this->accounts->purpose($a->account_kind, $a->sales_representative_id !== null ? (int) $a->sales_representative_id : null),
                'branch' => $branch ? ['id' => $branch->ulid, 'code' => $branch->code, 'name' => $branch->name] : null,
                'bank' => $bank ? ['id' => (int) $bank->id, 'code' => $bank->code, 'name' => $bank->name] : null,
                'bank_branch' => $a->bank_branch,
                'account_number' => $a->account_number,
                'currency_code' => $a->currency_code,
                'gl_account' => $gl ? ['id' => $gl->ulid, 'code' => $gl->code, 'name' => $gl->name] : null,
                'sales_representative' => $representative ? ['id' => $representative->ulid, 'code' => $representative->code, 'name' => $representative->name] : null,
                'balance' => number_format((float) ($balances[$a->gl_account_id] ?? 0), 2, '.', ''),
                'is_active' => $a->is_active,
            ];
        })->values();
    }
}
