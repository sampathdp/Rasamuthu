<?php

namespace App\Modules\Representatives\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Representatives\Models\CustomerRouteAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer on a route (open or historical assignment). Only business fields are shown;
 * customer coordinates are deliberately not part of this response.
 *
 * @mixin CustomerRouteAssignment
 */
class RouteCustomerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'visit_sequence' => $this->visit_sequence,
            'customer' => self::customerSummary($this->customer),
            'sales_route' => $this->whenLoaded('salesRoute', fn () => PublicReference::of($this->salesRoute)),
            'previous_sales_route' => $this->whenLoaded('previousSalesRoute', fn () => PublicReference::of($this->previousSalesRoute)),
            'assigned_from' => $this->assigned_from->toIso8601ZuluString(),
            'assigned_to' => $this->assigned_to?->toIso8601ZuluString(),
            'assigned_by' => $this->whenLoaded('assignedBy', fn () => $this->assignedBy?->name),
            'ended_by' => $this->whenLoaded('endedBy', fn () => $this->endedBy?->name),
            'end_reason' => $this->end_reason,
        ];
    }

    /**
     * @return array{id: string, code: string, name: string, phone: string|null, address: string|null, city: string|null, status: string}
     */
    public static function customerSummary(Customer $customer): array
    {
        /** @var CustomerAddress|null $address */
        $address = $customer->relationLoaded('addresses')
            ? $customer->addresses->sortByDesc('is_default')->first()
            : null;

        return [
            'id' => $customer->ulid,
            'code' => $customer->code,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'address' => $address === null ? null : trim($address->line1.($address->line2 ? ', '.$address->line2 : '')),
            'city' => $address?->city,
            'status' => $customer->status,
        ];
    }
}
