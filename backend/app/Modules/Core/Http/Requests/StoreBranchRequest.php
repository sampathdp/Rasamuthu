<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBranchRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $branch = $this->route('branch');
        $branchId = $branch instanceof Branch ? $branch->id : null;
        $required = $branchId === null ? 'required' : 'sometimes';

        return [
            'code' => [$branchId === null ? 'nullable' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('branches', 'code')->ignore($branchId)],
            'name' => [$required, 'string', 'max:150'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'business_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'taxpayer_identification_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'vat_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:200'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:200'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'district' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'is_head_office' => ['sometimes', 'boolean'],
        ];
    }
}
