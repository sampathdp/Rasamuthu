<?php

namespace App\Modules\Banking\Services;

use App\Modules\Banking\Models\Cheque;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\MasterData\Models\CashBankAccount;

/**
 * Creates register entries for cheques that arrive through a customer receipt or leave
 * through a supplier payment. It has no other dependencies, so the receipt and payment
 * services can use it without a cycle with the cheque service.
 */
class ChequeRegistrar
{
    /**
     * A cheque received from a customer. It starts in hand, in the account that took the money.
     *
     * @param  array{cheque_date?: string|null, bank_id?: int|null, drawer_name?: string|null}  $details
     */
    public function received(int $customerId, string $chequeNumber, string $amount, string $receivedOn, CashBankAccount $custody, array $details = []): Cheque
    {
        $number = trim($chequeNumber);
        if ($number === '') {
            throw new BusinessRuleException('CHEQUE_NUMBER_REQUIRED', 'A cheque payment needs the cheque number.');
        }
        if (mb_strlen($number) > 30) {
            throw new BusinessRuleException('CHEQUE_NUMBER_TOO_LONG', 'A cheque number is at most 30 characters. Put the bank in the bank field.');
        }
        $duplicate = Cheque::query()->where('direction', Cheque::RECEIVED)->where('customer_id', $customerId)->where('cheque_number', $number)
            ->where('status', '<>', Cheque::RETURNED)->exists();
        if ($duplicate) {
            throw new BusinessRuleException('CHEQUE_DUPLICATE', "Cheque {$number} is already recorded for this customer.", status: 409);
        }

        return Cheque::query()->create([
            'direction' => Cheque::RECEIVED,
            'cheque_number' => $number,
            'bank_id' => $details['bank_id'] ?? null,
            'cheque_date' => $details['cheque_date'] ?? $receivedOn,
            'received_on' => $receivedOn,
            'amount' => $amount,
            'drawer_name' => $details['drawer_name'] ?? null,
            'customer_id' => $customerId,
            'custody_account_id' => $custody->id,
            'status' => Cheque::IN_HAND,
        ]);
    }

    /** A cheque written to a supplier from a bank account. */
    public function issued(int $supplierId, string $chequeNumber, string $amount, string $chequeDate, string $issuedOn, CashBankAccount $from): Cheque
    {
        $number = trim($chequeNumber);
        if ($number === '') {
            throw new BusinessRuleException('CHEQUE_NUMBER_REQUIRED', 'A cheque payment needs the cheque number.');
        }
        if (mb_strlen($number) > 30) {
            throw new BusinessRuleException('CHEQUE_NUMBER_TOO_LONG', 'A cheque number is at most 30 characters.');
        }
        if (Cheque::query()->where('direction', Cheque::ISSUED)->where('issued_from_account_id', $from->id)->where('cheque_number', $number)->where('status', '<>', Cheque::CANCELLED)->exists()) {
            throw new BusinessRuleException('CHEQUE_DUPLICATE', "Cheque {$number} was already issued from {$from->code}.", status: 409);
        }

        return Cheque::query()->create([
            'direction' => Cheque::ISSUED,
            'cheque_number' => $number,
            'bank_id' => $from->bank_id,
            'cheque_date' => $chequeDate,
            'received_on' => $issuedOn,
            'amount' => $amount,
            'supplier_id' => $supplierId,
            'issued_from_account_id' => $from->id,
            'status' => Cheque::ISSUED_STATUS,
        ]);
    }
}
