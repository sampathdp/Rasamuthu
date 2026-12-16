<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Identity\Enums\UserStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
        $userId = $this->route('user')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'status' => ['sometimes', Rule::enum(UserStatus::class)],
            'default_branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'branch_locked' => ['sometimes', 'boolean'],
        ];
    }
}
