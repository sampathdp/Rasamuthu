<?php

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Username or email address. */
            'login' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:255'],
            /** Human readable client name, e.g. "Chrome on Windows" or "Rep tablet 04". */
            'device_name' => ['required', 'string', 'max:100'],
            /** Registered mobile device identifier (mobile app only). */
            'device_identifier' => ['nullable', 'string', 'max:100'],
        ];
    }
}
