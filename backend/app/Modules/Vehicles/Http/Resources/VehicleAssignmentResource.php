<?php

namespace App\Modules\Vehicles\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Vehicles\Models\VehicleAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VehicleAssignment
 */
class VehicleAssignmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'sales_representative' => PublicReference::of($this->salesRepresentative),
            'sales_route' => PublicReference::of($this->salesRoute),
            'driver_name' => $this->driver_name,
            'notes' => $this->notes,
            'assigned_from' => $this->assigned_from->toIso8601ZuluString(),
            'assigned_to' => $this->assigned_to?->toIso8601ZuluString(),
        ];
    }
}
