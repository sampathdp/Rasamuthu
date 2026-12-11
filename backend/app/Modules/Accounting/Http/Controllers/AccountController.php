<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Resources\AccountResource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountGroup;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * @tags Accounting - Chart of Accounts
 */
class AccountController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'account_type' => ['nullable', 'string', 'max:20'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $accounts = Account::query()
            ->with(['category', 'group'])
            ->when($validated['search'] ?? null, fn ($query, string $search) => $query->where(
                fn ($inner) => $inner->where('code', 'like', "{$search}%")->orWhere('name', 'like', "%{$search}%"),
            ))
            ->when($validated['account_type'] ?? null, fn ($query, string $type) => $query->whereHas('category', fn ($q) => $q->where('account_type', $type)))
            ->when(array_key_exists('is_active', $validated), fn ($query) => $query->where('is_active', (bool) $validated['is_active']))
            ->orderBy('code')
            ->get();

        return AccountResource::collection($accounts);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Z\-]+$/', 'unique:accounts,code'],
            'name' => ['required', 'string', 'max:150'],
            'account_group_code' => ['required', 'string', 'exists:account_groups,code'],
            'allow_manual_entries' => ['boolean'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $account = DB::transaction(function () use ($validated): Account {
            $group = AccountGroup::query()->where('code', $validated['account_group_code'])->firstOrFail();
            $account = Account::query()->create([
                'code' => $validated['code'],
                'name' => $validated['name'],
                'account_category_id' => $group->account_category_id,
                'account_group_id' => $group->id,
                'allow_manual_entries' => $validated['allow_manual_entries'] ?? true,
                'description' => $validated['description'] ?? null,
            ]);
            $this->auditLogger->record('account_created', 'accounting', $account, newValues: $account->only(['code', 'name', 'account_group_id']));

            return $account;
        });

        return ApiResponse::success(new AccountResource($account->load(['category', 'group'])), 201);
    }

    /**
     * Rename, (de)activate or change manual-entry permission. Codes and categories of
     * accounts are not editable once created to keep history consistent.
     */
    public function update(Request $request, Account $account): AccountResource
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
            'allow_manual_entries' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($account, $validated): void {
            $account->fill($validated);
            if ($account->isDirty()) {
                $this->auditLogger->recordModelChanges('account_updated', 'accounting', $account);
                $account->save();
            }
        });

        return new AccountResource($account->load(['category', 'group']));
    }
}
