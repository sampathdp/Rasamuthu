<?php

namespace App\Modules\MasterData\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Support\Facades\DB;

/**
 * Maintains cash and bank accounts: branch cash, representative cash floats and bank accounts.
 *
 * Each account posts to its own GL account. When none is chosen, a GL sub-account is created
 * next to the parent account of its kind (1010 cash, 1030 representative cash, 1100 bank) using
 * the next free code in that parent's range, so every float has its own ledger and balance.
 */
class CashBankAccountService
{
    /**
     * The parent GL account and the code range used for new sub-accounts of each purpose.
     *
     * @var array<string, array{parent: string, from: int, to: int}>
     */
    public const GL_RANGES = [
        'cash' => ['parent' => '1010', 'from' => 1011, 'to' => 1019],
        'float' => ['parent' => '1030', 'from' => 1031, 'to' => 1099],
        'bank' => ['parent' => '1100', 'from' => 1101, 'to' => 1149],
    ];

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array{code: string, name: string, account_kind: string, branch_id: int, bank_id?: ?int, bank_branch?: ?string, account_number?: ?string, sales_representative_id?: ?int, gl_account_id?: ?int}  $data
     */
    public function create(array $data): CashBankAccount
    {
        return DB::transaction(function () use ($data): CashBankAccount {
            $representativeId = $data['sales_representative_id'] ?? null;
            $this->assertRepresentativeLink($data['account_kind'], $representativeId);
            if ($representativeId !== null) {
                $this->assertNoOtherActiveFloat($representativeId);
            }

            $glAccountId = isset($data['gl_account_id'])
                ? $this->assertLinkableGlAccount($data['gl_account_id'])
                : $this->createGlAccount($this->purpose($data['account_kind'], $representativeId), $data['name']);

            $account = CashBankAccount::query()->create([
                'code' => $data['code'],
                'name' => $data['name'],
                'account_kind' => $data['account_kind'],
                'branch_id' => $data['branch_id'],
                'bank_id' => $data['account_kind'] === 'bank' ? ($data['bank_id'] ?? null) : null,
                'bank_branch' => $data['account_kind'] === 'bank' ? ($data['bank_branch'] ?? null) : null,
                'account_number' => $data['account_kind'] === 'bank' ? ($data['account_number'] ?? null) : null,
                'currency_code' => config('erp.base_currency', 'LKR'),
                'gl_account_id' => $glAccountId,
                'sales_representative_id' => $representativeId,
                'is_active' => true,
            ]);
            $this->auditLogger->record('cash_bank_account_created', 'collections', $account, newValues: $account->only([
                'code', 'name', 'account_kind', 'branch_id', 'bank_id', 'account_number', 'gl_account_id', 'sales_representative_id',
            ]));

            return $account;
        });
    }

    /**
     * Change the name, branch, bank details or the representative a float belongs to. The kind
     * and the GL account are fixed once created, so the ledger history stays with the account.
     *
     * @param  array{name?: string, branch_id?: int, bank_id?: ?int, bank_branch?: ?string, account_number?: ?string, sales_representative_id?: ?int}  $data
     */
    public function update(CashBankAccount $account, array $data): CashBankAccount
    {
        return DB::transaction(function () use ($account, $data): CashBankAccount {
            $account = CashBankAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($account->account_kind !== 'bank') {
                unset($data['bank_id'], $data['bank_branch'], $data['account_number']);
            }
            if (array_key_exists('sales_representative_id', $data)) {
                $this->assertRepresentativeLink($account->account_kind, $data['sales_representative_id']);
                if ($data['sales_representative_id'] !== null && $account->is_active) {
                    $this->assertNoOtherActiveFloat($data['sales_representative_id'], $account->id);
                }
            }

            $account->fill($data);
            if ($account->isDirty()) {
                $this->auditLogger->recordModelChanges('cash_bank_account_updated', 'collections', $account);
                $account->save();
            }

            return $account;
        });
    }

    public function setActive(CashBankAccount $account, bool $active): CashBankAccount
    {
        return DB::transaction(function () use ($account, $active): CashBankAccount {
            $account = CashBankAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($account->is_active === $active) {
                return $account;
            }
            if ($active && $account->sales_representative_id !== null) {
                $this->assertNoOtherActiveFloat((int) $account->sales_representative_id, $account->id);
            }
            if (! $active && DB::table('payment_methods')->where('default_cash_bank_account_id', $account->id)->exists()) {
                throw new BusinessRuleException('CASH_BANK_ACCOUNT_IN_USE', 'This account is the default account of a payment method. Choose another default before deactivating it.');
            }

            $account->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'cash_bank_account_activated' : 'cash_bank_account_deactivated', 'collections', $account);
            $account->save();

            return $account;
        });
    }

    /**
     * Whether the chart of accounts has the parent account representative floats are created
     * under, and a free code in its range, so a float needs no ledger account chosen by hand.
     */
    public function floatLedgerAvailable(): bool
    {
        return Account::query()->where('code', self::GL_RANGES['float']['parent'])->exists()
            && $this->nextGlCode('float') !== null;
    }

    /**
     * The code a new GL sub-account would get, or null when the range is full.
     */
    public function nextGlCode(string $purpose): ?string
    {
        $range = self::GL_RANGES[$purpose];
        $taken = Account::query()
            ->whereBetween('code', [(string) $range['from'], (string) $range['to']])
            ->pluck('code')
            ->flip();

        for ($code = $range['from']; $code <= $range['to']; $code++) {
            if (! $taken->has((string) $code)) {
                return (string) $code;
            }
        }

        return null;
    }

    /**
     * "float" for a representative's cash, otherwise the account kind.
     */
    public function purpose(string $kind, ?int $representativeId): string
    {
        if ($kind === 'bank') {
            return 'bank';
        }

        return $representativeId !== null ? 'float' : 'cash';
    }

    private function createGlAccount(string $purpose, string $name): int
    {
        $parent = Account::query()->where('code', self::GL_RANGES[$purpose]['parent'])->first();
        if ($parent === null) {
            throw new BusinessRuleException('GL_PARENT_ACCOUNT_MISSING', 'The chart of accounts has no account '.self::GL_RANGES[$purpose]['parent'].' to create the ledger account under. Choose an existing ledger account instead.');
        }
        $code = $this->nextGlCode($purpose);
        if ($code === null) {
            throw new BusinessRuleException('GL_CODE_RANGE_FULL', 'No free ledger account code is left for this kind of account. Create the ledger account in the chart of accounts and choose it here.');
        }

        $glAccount = Account::query()->create([
            'code' => $code,
            'name' => mb_substr($name, 0, 150),
            'account_category_id' => $parent->account_category_id,
            'account_group_id' => $parent->account_group_id,
            'currency_code' => $parent->currency_code,
            'is_control_account' => false,
            'allow_manual_entries' => $parent->allow_manual_entries,
            'description' => 'Ledger of cash/bank account '.$name,
        ]);
        $this->auditLogger->record('account_created', 'accounting', $glAccount, newValues: $glAccount->only(['code', 'name', 'account_group_id']));

        return $glAccount->id;
    }

    /**
     * An existing GL account may be used when it is an active asset account not already behind
     * another cash or bank account and not a control account.
     */
    private function assertLinkableGlAccount(int $glAccountId): int
    {
        $glAccount = Account::query()->with('category')->findOrFail($glAccountId);
        if (! $glAccount->is_active || $glAccount->is_control_account || $glAccount->category->account_type->value !== 'asset') {
            throw new BusinessRuleException('GL_ACCOUNT_NOT_ALLOWED', 'Choose an active asset ledger account that is not a control account.', ['gl_account_id' => $glAccount->ulid]);
        }
        if (CashBankAccount::query()->where('gl_account_id', $glAccountId)->exists()) {
            throw new BusinessRuleException('GL_ACCOUNT_ALREADY_LINKED', 'Ledger account '.$glAccount->code.' already belongs to another cash or bank account.', ['gl_account_id' => $glAccount->ulid]);
        }

        return $glAccount->id;
    }

    private function assertRepresentativeLink(string $kind, ?int $representativeId): void
    {
        if ($representativeId !== null && $kind !== 'cash') {
            throw new BusinessRuleException('FLOAT_MUST_BE_CASH', 'Only a cash account can be a sales representative\'s float.');
        }
    }

    /**
     * Cash sales and the mobile app pick a representative's float automatically, so each
     * representative has at most one active float.
     */
    private function assertNoOtherActiveFloat(int $representativeId, ?int $exceptId = null): void
    {
        $existing = CashBankAccount::query()
            ->where('sales_representative_id', $representativeId)
            ->where('is_active', true)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->first();
        if ($existing !== null) {
            throw new BusinessRuleException('REPRESENTATIVE_FLOAT_EXISTS', 'This sales representative already has an active cash float ('.$existing->code.'). Deactivate it first.', ['cash_bank_account_id' => $existing->ulid]);
        }
    }
}
