<?php

namespace App\Modules\Representatives\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Representatives\Models\SalesRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesRoute
 */
class SalesRouteResource extends JsonResource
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
            'area' => $this->area,
            'description' => $this->description,
            'status' => $this->is_active ? 'active' : 'inactive',
            'branch' => $this->whenLoaded('branch', fn () => PublicReference::of($this->branch)),
            'customer_count' => $this->whenCounted('openCustomerAssignments'),
            'schedules' => SalesRouteScheduleResource::collection($this->whenLoaded('schedules')),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
