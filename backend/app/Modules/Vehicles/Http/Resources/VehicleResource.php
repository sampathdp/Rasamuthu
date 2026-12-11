<?php

namespace App\Modules\Vehicles\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Vehicles\Models\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Vehicle
 */
class VehicleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'registration_number' => $this->registration_number,
            'vehicle_type' => $this->vehicle_type,
            'make' => $this->make,
            'model' => $this->model,
            'manufacture_year' => $this->manufacture_year,
            'load_capacity_kg' => $this->load_capacity_kg !== null ? (string) $this->load_capacity_kg : null,
            'ownership' => $this->ownership,
            'revenue_licence_expiry' => $this->revenue_licence_expiry?->toDateString(),
            'insurance_expiry' => $this->insurance_expiry?->toDateString(),
            'emission_test_expiry' => $this->emission_test_expiry?->toDateString(),
            'current_odometer_km' => $this->current_odometer_km,
            'status' => $this->status,
            'branch' => $this->whenLoaded('branch', fn () => PublicReference::of($this->branch)),
            'warehouse' => $this->whenLoaded('warehouse', fn () => PublicReference::of($this->warehouse)),
            'current_assignment' => $this->whenLoaded('currentAssignment', fn () => $this->currentAssignment === null
                ? null
                : new VehicleAssignmentResource($this->currentAssignment->loadMissing(['salesRepresentative', 'salesRoute']))),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
