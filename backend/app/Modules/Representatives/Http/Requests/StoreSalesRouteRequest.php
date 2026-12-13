<?php

namespace App\Modules\Representatives\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Representatives\Models\SalesRoute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (all required fields) or update (every field optional) a sales route.
 */
class StoreSalesRouteRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $route = $this->route('salesRoute');
        $routeId = $route instanceof SalesRoute ? $route->id : null;
        $required = $routeId === null ? 'required' : 'sometimes';

        return [
            'code' => [$routeId === null ? 'nullable' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('sales_routes', 'code')->ignore($routeId)],
            'name' => [$required, 'string', 'max:150'],
            'branch_id' => [$required, ...$this->publicIdRule('branches', 'is_active')],
            'area' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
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
