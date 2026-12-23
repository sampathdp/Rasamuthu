<?php

namespace App\Modules\Customers\Http\Requests;

use App\Modules\Core\Support\BusinessClock;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The amount is signed: positive when the customer owes us, negative when we owe the customer.
 * The date may be in the past, for a balance that has been outstanding since before go-live.
 */
class StoreCustomerOpeningBalanceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'decimal:0,2', 'between:-9999999999999999.99,9999999999999999.99'],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.BusinessClock::todayString()],
        ];
    }
}
