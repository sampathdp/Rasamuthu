<?php

namespace App\Modules\Customers\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Credit terms. When credit is allowed the limit and the credit days must both be stated
 * explicitly: no default terms are assumed. Negative limits are rejected (also by a CHECK).
 */
class UpdateCustomerCreditRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_credit_allowed' => ['required', 'boolean'],
            'credit_limit' => ['required_if_accepted:is_credit_allowed', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999999999999.99'],
            'credit_days' => ['required_if_accepted:is_credit_allowed', 'nullable', 'integer', 'min:0', 'max:65535'],
            'payment_term_id' => ['sometimes', 'nullable', ...$this->publicIdRule('payment_terms', 'is_active')],
        ];
    }

    /**
     * @return array{is_credit_allowed: bool, credit_limit?: string|null, credit_days?: int|null, payment_term_id?: int|null}
     */
    public function payload(): array
    {
        /** @var array{is_credit_allowed: bool, credit_limit?: string|null, credit_days?: int|null, payment_term_id?: int|null} $data */
        $data = $this->resolvePublicIds($this->validated(), ['payment_term_id' => ['payment_terms', 'payment_term_id']]);
        $data['is_credit_allowed'] = $this->boolean('is_credit_allowed');

        return $data;
    }
}
