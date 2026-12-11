<?php

namespace App\Modules\Vehicles\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;

class AssignVehicleRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sales_representative_id' => ['required', ...$this->publicIdRule('sales_representatives', 'status')],
            'sales_route_id' => ['nullable', ...$this->publicIdRule('sales_routes', 'is_active')],
            'driver_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
            'assigned_from' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array{sales_representative_id: int, sales_route_id?: int|null, driver_name?: string|null, notes?: string|null, assigned_from?: string|null}
     */
    public function payload(): array
    {
        /** @var array{sales_representative_id: int, sales_route_id?: int|null, driver_name?: string|null, notes?: string|null, assigned_from?: string|null} $data */
        $data = $this->resolvePublicIds($this->validated(), [
            'sales_representative_id' => ['sales_representatives', 'sales_representative_id'],
            'sales_route_id' => ['sales_routes', 'sales_route_id'],
        ]);

        return $data;
    }
}
