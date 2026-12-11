<?php

namespace App\Modules\Tax\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Identity\Models\User;
use App\Modules\Tax\Models\TaxType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tax type settings. GL accounts decide where tax is posted, so setting them also requires
 * "accounting.accounts.manage" (the rule Phase 2.1 applies to category and warehouse accounts).
 * No tax type, compounding rule or calculation order is assumed: the business enters them.
 */
class StoreTaxTypeRequest extends FormRequest
{
    use ResolvesPublicIds;

    private const ACCOUNT_FIELDS = ['output_account_id', 'input_account_id', 'expense_account_id'];

    public function authorize(): bool
    {
        if (! $this->hasAny(self::ACCOUNT_FIELDS)) {
            return true;
        }

        $user = $this->user();

        return $user instanceof User && $user->hasPermission('accounting.accounts.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = $this->route('taxType');
        $typeId = $type instanceof TaxType ? $type->id : null;
        $required = $typeId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('tax_types', 'code')->ignore($typeId)],
            'name' => [$required, 'string', 'max:100'],
            'applies_to' => [$required, Rule::in(TaxType::APPLIES_TO)],
            'is_recoverable' => [$required, 'boolean'],
            'calculation_order' => [$required, 'integer', 'min:1', 'max:255'],
            'is_compound' => [$required, 'boolean'],
            'output_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
            'input_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
            'expense_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'output_account_id' => ['accounts', 'output_account_id'],
            'input_account_id' => ['accounts', 'input_account_id'],
            'expense_account_id' => ['accounts', 'expense_account_id'],
        ]);
    }
}
