<?php

namespace App\Modules\Collections\Services;

use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;

/**
 * The payment methods and receiving accounts a collection can be recorded with, in the shape
 * shared by the collection endpoints and the mobile offline snapshot.
 */
class CollectionLookupService
{
    public function __construct(private readonly ReceiptVisibility $visibility) {}

    /**
     * Active payment methods. `id` is the method code.
     *
     * @return list<array<string, mixed>>
     */
    public function paymentMethods(): array
    {
        return PaymentMethod::query()->where('is_active', true)->orderBy('id')->get()->map(fn (PaymentMethod $m): array => [
            'id' => $m->code,
            'code' => $m->code,
            'name' => $m->name,
            'method_type' => $m->method_type,
            'requires_reference' => $m->requires_reference,
            'default_cash_bank_account_id' => $m->default_cash_bank_account_id
                ? CashBankAccount::query()->whereKey($m->default_cash_bank_account_id)->value('ulid')
                : null,
        ])->values()->all();
    }

    /**
     * Active cash and bank accounts. `is_own_float` marks the user's own cash float.
     *
     * @return list<array<string, mixed>>
     */
    public function cashBankAccounts(User $user): array
    {
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($user);
        $accounts = CashBankAccount::query()->where('is_active', true)->orderBy('code')->get();
        $branches = DB::table('branches')->whereIn('id', $accounts->pluck('branch_id'))->pluck('ulid', 'id');
        $representatives = DB::table('sales_representatives')->whereIn('id', $accounts->pluck('sales_representative_id')->filter())->get(['id', 'ulid', 'code', 'name'])->keyBy('id');

        return $accounts->map(fn (CashBankAccount $a): array => [
            'id' => $a->ulid,
            'code' => $a->code,
            'name' => $a->name,
            'account_kind' => $a->account_kind,
            'branch_id' => $branches[$a->branch_id] ?? null,
            'sales_representative' => ($rep = $representatives[$a->sales_representative_id] ?? null) ? ['id' => $rep->ulid, 'code' => $rep->code, 'name' => $rep->name] : null,
            'is_own_float' => $ownRepresentativeId !== null && $ownRepresentativeId !== 0 && (int) $a->sales_representative_id === $ownRepresentativeId,
        ])->values()->all();
    }
}
