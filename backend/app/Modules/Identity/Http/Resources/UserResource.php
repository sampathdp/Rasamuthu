<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'status' => $this->status->value,
            'must_change_password' => $this->must_change_password,
            'last_login_at' => $this->last_login_at?->toIso8601ZuluString(),
            'branch_locked' => $this->resource->isBranchLocked(),
            'default_branch' => $this->whenLoaded('defaultBranch', fn () => $this->defaultBranch ? ['id' => $this->defaultBranch->ulid, 'code' => $this->defaultBranch->code, 'name' => $this->defaultBranch->name] : null),
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('code')->values()),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
