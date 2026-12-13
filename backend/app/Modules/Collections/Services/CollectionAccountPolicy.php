<?php

namespace App\Modules\Collections\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Sales\Models\SalesInvoice;

/**
 * Where collected money may be recorded (decision BD-12, common van-sales practice):
 *
 * - A representative keeps the cash and cheques they collect in their own custody until they
 *   deposit them, so cash and cheque collections go only into a cash/bank account assigned to
 *   that representative (their cash float).
 * - Bank transfers and card payments reach the company bank directly, so they go only into a
 *   bank account, never into anyone's cash float.
 * - Office users (no representative restriction) may use any active account.
 */
class CollectionAccountPolicy
{
    /** Payment method types the collector physically holds. */
    private const CUSTODY_TYPES = ['cash', 'cheque'];

    /**
     * @param  int|null  $representativeId  the collecting representative, or null for an office user
     */
    public function assertAllowed(?int $representativeId, PaymentMethod $method, CashBankAccount $account): void
    {
        if ($representativeId === null || $representativeId === 0) {
            return;
        }

        if (in_array($method->method_type, self::CUSTODY_TYPES, true)) {
            if ((int) $account->sales_representative_id !== $representativeId) {
                throw new BusinessRuleException(
                    'COLLECTION_ACCOUNT_NOT_ALLOWED',
                    "{$method->name} collected by a representative must go into their own cash account, not {$account->code}.",
                    ['payment_method' => $method->code, 'account' => $account->code],
                );
            }

            return;
        }

        if ($account->account_kind !== 'bank') {
            throw new BusinessRuleException(
                'COLLECTION_ACCOUNT_NOT_ALLOWED',
                "{$method->name} payments go into a company bank account, not {$account->code}.",
                ['payment_method' => $method->code, 'account' => $account->code],
            );
        }
    }

    /**
     * The account a cash sale is paid into: the representative's own cash float, else the
     * branch cash account, else any company cash account. Null when none is configured.
     */
    public function cashSaleAccount(SalesInvoice $invoice): ?CashBankAccount
    {
        if ($invoice->sales_representative_id !== null) {
            $own = CashBankAccount::query()
                ->where('is_active', true)
                ->where('account_kind', 'cash')
                ->where('sales_representative_id', $invoice->sales_representative_id)
                ->orderBy('id')
                ->first();
            if ($own !== null) {
                return $own;
            }
        }

        $company = CashBankAccount::query()
            ->where('is_active', true)
            ->where('account_kind', 'cash')
            ->whereNull('sales_representative_id');

        return (clone $company)->where('branch_id', $invoice->branch_id)->orderBy('id')->first()
            ?? $company->orderBy('id')->first();
    }
}
