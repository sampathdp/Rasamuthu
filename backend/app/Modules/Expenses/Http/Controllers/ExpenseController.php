<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Expenses\Services\ExpenseVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @tags Expenses
 */
class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenses,
        private readonly ExpenseVisibility $visibility,
    ) {}

    /** Expenses the user may see, newest first. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['expense_date', 'total_amount', 'created_at'], [
            'status' => ['nullable', Rule::in(array_map(fn (DocumentStatus $s): string => $s->value, DocumentStatus::cases()))],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'category_id' => ['nullable', 'integer'],
        ]));
        /** @var User $user */
        $user = $request->user();
        $restricted = $this->visibility->restrictedRepresentativeId($user);

        $query = Expense::query()->with(['category', 'branch', 'paidFrom', 'supplier'])
            ->when($restricted !== null, fn ($q) => $q->where('sales_representative_id', $restricted === 0 ? -1 : $restricted))
            ->when($validated['status'] ?? null, fn ($q, string $v) => $q->where('status', $v))
            ->when($validated['date_from'] ?? null, fn ($q, string $v) => $q->where('expense_date', '>=', $v))
            ->when($validated['date_to'] ?? null, fn ($q, string $v) => $q->where('expense_date', '<=', $v))
            ->when($validated['category_id'] ?? null, fn ($q, int $v) => $q->where('expense_category_id', $v));
        ListQuery::search($query, $validated['search'] ?? null, ['expense_number', 'payee_name', 'description', 'reference']);
        ListQuery::sort($query, $validated['sort'] ?? null, '-expense_date');
        $page = $query->orderByDesc('id')->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (Expense $e): array => $this->present($e)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /** Categories, paying accounts, suppliers and payment methods the expense form offers. */
    public function options(): JsonResponse
    {
        return ApiResponse::success([
            'branches' => Branch::query()->where('is_active', true)->orderBy('code')->get()->map(fn (Branch $b): array => ['id' => $b->ulid, 'code' => $b->code, 'name' => $b->name])->values(),
            'categories' => ExpenseCategory::query()->where('is_active', true)->orderBy('code')->get()->map(fn (ExpenseCategory $c): array => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'requires_approval' => $c->requires_approval])->values(),
            'paid_from_accounts' => CashBankAccount::query()->where('is_active', true)->orderBy('code')->get()->map(fn (CashBankAccount $a): array => ['id' => $a->ulid, 'code' => $a->code, 'name' => $a->name, 'account_kind' => $a->account_kind, 'branch_id' => (int) $a->branch_id])->values(),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get()->map(fn (Supplier $s): array => ['id' => $s->ulid, 'code' => $s->code, 'name' => $s->name])->values(),
            'payment_methods' => DB::table('payment_methods')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'locked_branch_id' => BranchAccess::lockedBranchId(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->resolvePublicIds($request);
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'expense_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'net_amount' => ['required', 'decimal:0,2', 'gt:0'],
            'tax_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'payee_name' => ['nullable', 'string', 'max:150'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'paid_from_account_id' => ['nullable', 'integer', 'exists:cash_bank_accounts,id'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($user);
        if ($ownRepresentativeId !== null && $ownRepresentativeId !== 0) {
            // A representative records expenses only under their own name.
            if (isset($validated['sales_representative_id']) && (int) $validated['sales_representative_id'] !== $ownRepresentativeId) {
                throw new BusinessRuleException('FORBIDDEN', 'You can only record expenses for your own sales representative.', status: 403);
            }
            $validated['sales_representative_id'] = $ownRepresentativeId;
        }

        return ApiResponse::success($this->present($this->expenses->submit($validated + ['origin' => 'web'])), 201);
    }

    public function show(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);

        return ApiResponse::success($this->present($expense));
    }

    public function approve(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);

        return ApiResponse::success($this->present($this->expenses->approve($expense)));
    }

    public function reject(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->expenses->reject($expense, $validated['reason'])));
    }

    public function post(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);

        return ApiResponse::success($this->present($this->expenses->post($expense)));
    }

    public function reverse(Request $request, Expense $expense): JsonResponse
    {
        $this->ensureVisible($request, $expense);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->expenses->reverse($expense, $validated['reason'])));
    }

    /**
     * The web client sends public ULIDs for branches, suppliers and cash/bank accounts; the
     * mobile contract sends integer ids. Both are accepted.
     */
    private function resolvePublicIds(Request $request): void
    {
        $tables = ['branch_id' => 'branches', 'supplier_id' => 'suppliers', 'paid_from_account_id' => 'cash_bank_accounts'];
        foreach ($tables as $key => $table) {
            $value = $request->input($key);
            if (is_string($value) && strlen($value) === 26) {
                $id = DB::table($table)->where('ulid', $value)->value('id');
                if ($id !== null) {
                    $request->merge([$key => $id]);
                }
            }
        }
    }

    /**
     * Out-of-scope expenses answer 404 so another representative's expense ids cannot be probed.
     */
    private function ensureVisible(Request $request, Expense $expense): void
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->visibility->canSee($user, $expense)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Expense $expense): array
    {
        return [
            'id' => $expense->ulid,
            'expense_number' => $expense->expense_number,
            'expense_date' => $expense->expense_date->toDateString(),
            'status' => $expense->status->value,
            'origin' => $expense->origin,
            'payee_name' => $expense->payee_name,
            'net_amount' => (string) $expense->net_amount,
            'tax_amount' => (string) $expense->tax_amount,
            'total_amount' => (string) $expense->total_amount,
            'description' => $expense->description,
            'rejection_reason' => $expense->rejection_reason,
            'reference' => $expense->reference,
            'category' => $expense->relationLoaded('category') && $expense->category ? ['id' => $expense->category->id, 'code' => $expense->category->code, 'name' => $expense->category->name] : null,
            'branch' => $expense->relationLoaded('branch') ? PublicReference::of($expense->branch) : null,
            'paid_from_account' => $expense->relationLoaded('paidFrom') ? PublicReference::of($expense->paidFrom) : null,
            'supplier' => $expense->relationLoaded('supplier') ? PublicReference::of($expense->supplier) : null,
            'created_by_me' => $expense->created_by !== null && (int) $expense->created_by === (int) auth()->id(),
            'approved_at' => $expense->approved_at?->toIso8601String(),
            'posted_at' => $expense->posted_at?->toIso8601String(),
            'reversal_reason' => $expense->reversal_reason,
        ];
    }
}
