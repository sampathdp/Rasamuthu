<?php

namespace App\Modules\Vehicles\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "vehicle_type" and "ownership" are free text (lower-case words) until the business
 * confirms the lists of values.
 */
class StoreVehicleRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $vehicle = $this->route('vehicle');
        $vehicleId = $vehicle instanceof Vehicle ? $vehicle->id : null;
        $required = $vehicleId === null ? 'required' : 'sometimes';

        return [
            'code' => [$vehicleId === null ? 'nullable' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('vehicles', 'code')->ignore($vehicleId)],
            'registration_number' => [$required, 'string', 'max:20', Rule::unique('vehicles', 'registration_number')->ignore($vehicleId)],
            'branch_id' => [$required, ...$this->publicIdRule('branches', 'is_active')],
            'vehicle_type' => [$required, 'string', 'max:30', 'regex:/^[a-z][a-z0-9_]*$/'],
            'make' => ['sometimes', 'nullable', 'string', 'max:60'],
            'model' => ['sometimes', 'nullable', 'string', 'max:60'],
            'manufacture_year' => ['sometimes', 'nullable', 'integer', 'min:1950', 'max:'.((int) date('Y') + 1)],
            'load_capacity_kg' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:99999999'],
            'ownership' => ['sometimes', 'string', 'max:20', 'regex:/^[a-z][a-z0-9_]*$/'],
            'revenue_licence_expiry' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'insurance_expiry' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'emission_test_expiry' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'current_odometer_km' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:4294967295'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), ['branch_id' => ['branches', 'branch_id']]);
    }
}
