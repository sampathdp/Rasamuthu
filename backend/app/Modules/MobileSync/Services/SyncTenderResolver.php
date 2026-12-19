<?php

namespace App\Modules\MobileSync\Services;

use App\Modules\Collections\Services\CollectionAccountPolicy;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;

/**
 * Turns the payment lines a phone uploads (method code, account ULID) into the tenders of a
 * customer receipt, checking that the representative may collect into each account.
 */
class SyncTenderResolver
{
    public function __construct(private readonly CollectionAccountPolicy $accountPolicy) {}

    /**
     * Validation rules for a list of payment lines under "payments".
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'payments.*.payment_method_code' => ['required', 'string', 'exists:payment_methods,code'],
            'payments.*.cash_bank_account_id' => ['required', 'string', 'exists:cash_bank_accounts,ulid'],
            'payments.*.amount' => ['required', 'decimal:0,2', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
            'payments.*.cheque_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return list<array{payment_method_id: int, cash_bank_account_id: int, amount: string, reference: string|null, cheque_date: string|null}>
     */
    public function resolve(array $payments, ?int $representativeId): array
    {
        $methods = PaymentMethod::query()->whereIn('code', array_column($payments, 'payment_method_code'))->get()->keyBy('code');
        $accounts = CashBankAccount::query()->whereIn('ulid', array_column($payments, 'cash_bank_account_id'))->get()->keyBy('ulid');

        return array_map(function (array $payment) use ($methods, $accounts, $representativeId): array {
            $method = $methods[$payment['payment_method_code']];
            $account = $accounts[$payment['cash_bank_account_id']];
            $this->accountPolicy->assertAllowed($representativeId, $method, $account);

            return [
                'payment_method_id' => (int) $method->id,
                'cash_bank_account_id' => (int) $account->id,
                'amount' => (string) $payment['amount'],
                'reference' => $payment['reference'] ?? null,
                'cheque_date' => $payment['cheque_date'] ?? null,
            ];
        }, array_values($payments));
    }
}
