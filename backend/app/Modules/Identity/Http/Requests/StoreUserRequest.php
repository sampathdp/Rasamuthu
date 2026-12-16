<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Core\Http\PublicIdInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    /**
     * The default branch may be an internal id or a public ULID (ADR-0002 transition).
     */
    protected function prepareForValidation(): void
    {
        PublicIdInput::toInternalIds($this, ['default_branch_id' => 'branches']);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'max:60', 'alpha_dash', 'unique:users,username'],
            'email' => ['nullable', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'string', Password::min(10)->letters()->mixedCase()->numbers()],
            'default_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'branch_locked' => ['sometimes', 'boolean'],
            'roles' => ['array'],
            'roles.*' => ['string', 'exists:roles,code'],
        ];
    }
}
