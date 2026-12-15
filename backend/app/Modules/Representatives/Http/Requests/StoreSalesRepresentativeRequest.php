<?php

namespace App\Modules\Representatives\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/**
 * "user_id" is the ULID of an active user account not yet linked to another representative.
 * "cash_holding_limit" has no assumed value: it stays 0 until the business sets it.
 *
 * On create only, "login" {username, password, email?} makes the user account (role
 * sales_representative, branch and phone from the representative) and links it, instead of
 * "user_id". It needs the users.manage permission as well.
 */
class StoreSalesRepresentativeRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $representative = $this->route('salesRepresentative');
        $representativeId = $representative instanceof SalesRepresentative ? $representative->id : null;
        $required = $representativeId === null ? 'required' : 'sometimes';

        return [
            'code' => [$representativeId === null ? 'nullable' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('sales_representatives', 'code')->ignore($representativeId)],
            'name' => [$required, 'string', 'max:150'],
            'branch_id' => [$required, ...$this->publicIdRule('branches', 'is_active')],
            'user_id' => ['sometimes', 'nullable', 'prohibits:login', ...$this->publicIdRule('users', 'status')],
            'login' => [$representativeId === null ? 'sometimes' : 'prohibited', 'array'],
            'login.username' => ['required_with:login', 'string', 'max:60', 'alpha_dash', 'unique:users,username'],
            'login.email' => ['nullable', 'email', 'max:150', 'unique:users,email'],
            'login.password' => ['required_with:login', 'string', Password::min(10)->letters()->mixedCase()->numbers()],
            'nic_number' => ['sometimes', 'nullable', 'string', 'max:20', Rule::unique('sales_representatives', 'nic_number')->ignore($representativeId)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'joined_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'cash_holding_limit' => ['sometimes', 'decimal:0,2', 'min:0', 'max:9999999999999999.99'],
        ];
    }

    /**
     * A user can be linked to at most one representative (also a unique index).
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->has('login') && ! $this->user()?->can('users.manage')) {
                $validator->errors()->add('login', 'Creating a login needs the users.manage permission.');
            }
            $userUlid = $this->input('user_id');
            if (! is_string($userUlid) || $validator->errors()->has('user_id')) {
                return;
            }
            $representative = $this->route('salesRepresentative');
            $linked = DB::table('sales_representatives')
                ->join('users', 'users.id', '=', 'sales_representatives.user_id')
                ->where('users.ulid', $userUlid)
                ->when($representative instanceof SalesRepresentative, fn ($query) => $query->where('sales_representatives.id', '<>', $representative->id))
                ->exists();
            if ($linked) {
                $validator->errors()->add('user_id', 'This user is already linked to another sales representative.');
            }
        }];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $validated = $this->validated();
        $login = $validated['login'] ?? null;
        unset($validated['login']);

        return $this->resolvePublicIds($validated, [
            'branch_id' => ['branches', 'branch_id'],
            'user_id' => ['users', 'user_id'],
        ]) + ($login === null ? [] : ['login' => $login]);
    }
}
