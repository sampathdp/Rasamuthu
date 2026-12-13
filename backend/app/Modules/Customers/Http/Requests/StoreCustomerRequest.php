<?php

namespace App\Modules\Customers\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Customers\Models\Customer;
use App\Modules\MasterData\Http\Requests\Concerns\HasPartyContactRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Credit terms are not accepted here: they change only through
 * PUT customers/{customer}/credit ("master_data.customers.manage_credit").
 */
class StoreCustomerRequest extends FormRequest
{
    use HasPartyContactRules, ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $customer = $this->route('customer');
        $customerId = $customer instanceof Customer ? $customer->id : null;
        $required = $customerId === null ? 'required' : 'sometimes';

        return [
            // Optional on create: CustomerService assigns the next code when it is empty.
            'code' => [$customerId === null ? 'nullable' : 'sometimes', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', Rule::unique('customers', 'code')->ignore($customerId)],
            'name' => [$required, 'string', 'max:200'],
            'business_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'branch_id' => [$required, ...$this->publicIdRule('branches', 'is_active')],
            'category_id' => ['sometimes', 'nullable', ...$this->publicIdRule('customer_categories', 'is_active')],
            'sales_route_id' => ['sometimes', 'nullable', ...$this->publicIdRule('sales_routes', 'is_active')],
            'sales_representative_id' => ['sometimes', 'nullable', ...$this->publicIdRule('sales_representatives', 'status')],
            'price_list_id' => ['sometimes', 'nullable', ...$this->publicIdRule('price_lists', 'is_active')],
            'tax_category_id' => ['sometimes', 'nullable', ...$this->publicIdRule('tax_categories', 'is_active')],
            'business_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'vat_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'nic_number' => ['sometimes', 'nullable', 'string', 'max:20'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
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
            'branch_id' => ['branches', 'branch_id'],
            'category_id' => ['customer_categories', 'customer_category_id'],
            'sales_route_id' => ['sales_routes', 'sales_route_id'],
            'sales_representative_id' => ['sales_representatives', 'default_sales_representative_id'],
            'price_list_id' => ['price_lists', 'price_list_id'],
            'tax_category_id' => ['tax_categories', 'tax_category_id'],
        ]);
    }
}
