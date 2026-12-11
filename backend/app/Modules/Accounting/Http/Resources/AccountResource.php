<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Account
 */
class AccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'name' => $this->name,
            'account_type' => $this->whenLoaded('category', fn () => $this->category->account_type->value),
            'group' => $this->whenLoaded('group', fn () => ['code' => $this->group->code, 'name' => $this->group->name]),
            'is_control_account' => $this->is_control_account,
            'allow_manual_entries' => $this->allow_manual_entries,
            'is_system' => $this->is_system,
            'is_active' => $this->is_active,
            'description' => $this->description,
        ];
    }
}
