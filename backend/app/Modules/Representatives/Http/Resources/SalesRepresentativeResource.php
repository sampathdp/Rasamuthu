<?php

namespace App\Modules\Representatives\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesRepresentative
 */
class SalesRepresentativeResource extends JsonResource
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
            'status' => $this->status,
            'branch' => $this->whenLoaded('branch', fn () => PublicReference::of($this->branch)),
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->ulid,
                'username' => $this->user->username,
                'name' => $this->user->name,
            ]),
            'nic_number' => $this->nic_number,
            'phone' => $this->phone,
            'joined_on' => $this->joined_on?->toDateString(),
            'cash_holding_limit' => (string) $this->cash_holding_limit,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
