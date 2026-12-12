<?php

namespace App\Modules\Representatives\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Plan a representative (and optionally a vehicle) on a route for one weekday.
 * day_of_week is ISO-8601: 1 = Monday ... 7 = Sunday.
 */
class StoreRouteScheduleRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'sales_representative_id' => ['required', ...$this->publicIdRule('sales_representatives', 'status')],
            'vehicle_id' => ['nullable', ...$this->publicIdRule('vehicles', 'status')],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array{day_of_week: int, sales_representative_id: int, vehicle_id?: int|null, effective_from?: string|null, effective_to?: string|null, notes?: string|null}
     */
    public function payload(): array
    {
        /** @var array{day_of_week: int, sales_representative_id: int, vehicle_id?: int|null, effective_from?: string|null, effective_to?: string|null, notes?: string|null} $data */
        $data = $this->resolvePublicIds($this->validated(), [
            'sales_representative_id' => ['sales_representatives', 'sales_representative_id'],
            'vehicle_id' => ['vehicles', 'vehicle_id'],
        ]);

        return $data;
    }
}
