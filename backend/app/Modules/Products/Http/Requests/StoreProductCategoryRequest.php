<?php

namespace App\Modules\Products\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Identity\Models\User;
use App\Modules\Products\Models\ProductCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Category posting accounts influence the GL (inventory reconciliation reads the category
 * inventory account), so setting them also requires "accounting.accounts.manage".
 */
class StoreProductCategoryRequest extends FormRequest
{
    use ResolvesPublicIds;

    private const ACCOUNT_FIELDS = ['revenue_account_id', 'cogs_account_id', 'inventory_account_id'];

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
        $category = $this->route('productCategory');
        $categoryId = $category instanceof ProductCategory ? $category->id : null;
        $required = $categoryId === null ? 'required' : 'sometimes';

        return [
            'code' => [$categoryId === null ? 'nullable' : 'sometimes', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('product_categories', 'code')->ignore($categoryId)],
            'name' => [$required, 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'parent_id' => ['sometimes', 'nullable', ...$this->publicIdRule('product_categories')],
            'revenue_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
            'cogs_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
            'inventory_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'parent_id' => ['product_categories', 'parent_id'],
            'revenue_account_id' => ['accounts', 'revenue_account_id'],
            'cogs_account_id' => ['accounts', 'cogs_account_id'],
            'inventory_account_id' => ['accounts', 'inventory_account_id'],
        ]);
    }
}
