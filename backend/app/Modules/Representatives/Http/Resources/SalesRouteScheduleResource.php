<?php

namespace App\Modules\Representatives\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Representatives\Models\SalesRouteSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesRouteSchedule
 */
class SalesRouteScheduleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'sales_route' => $this->whenLoaded('salesRoute', fn () => PublicReference::of($this->salesRoute)),
            'day_of_week' => $this->day_of_week,
            'day_name' => SalesRouteSchedule::DAY_NAMES[$this->day_of_week],
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn () => PublicReference::of($this->salesRepresentative)),
            'vehicle' => $this->whenLoaded('vehicle', fn () => $this->vehicle === null ? null
                : ['id' => $this->vehicle->ulid, 'code' => $this->vehicle->code, 'name' => $this->vehicle->registration_number]),
            'effective_from' => $this->effective_from->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'notes' => $this->notes,
            'ended_at' => $this->ended_at?->toIso8601ZuluString(),
        ];
    }
}
