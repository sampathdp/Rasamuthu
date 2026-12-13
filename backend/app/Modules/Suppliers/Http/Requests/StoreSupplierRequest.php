<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\MasterData\Http\Requests\Concerns\HasPartyContactRules;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierRequest extends FormRequest
{
    use HasPartyContactRules, ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $supplier = $this->route('supplier');
        $supplierId = $supplier instanceof Supplier ? $supplier->id : null;
        $required = $supplierId === null ? 'required' : 'sometimes';

        return [
            'code' => [$supplierId === null ? 'nullable' : 'sometimes', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', Rule::unique('suppliers', 'code')->ignore($supplierId)],
            'name' => [$required, 'string', 'max:200'],
            'business_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'payment_term_id' => ['sometimes', 'nullable', ...$this->publicIdRule('payment_terms', 'is_active')],
            'tax_category_id' => ['sometimes', 'nullable', ...$this->publicIdRule('tax_categories', 'is_active')],
            'business_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'vat_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'credit_days' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bank_account_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ...$this->partyContactRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'payment_term_id' => ['payment_terms', 'payment_term_id'],
            'tax_category_id' => ['tax_categories', 'tax_category_id'],
        ]);
    }
}
