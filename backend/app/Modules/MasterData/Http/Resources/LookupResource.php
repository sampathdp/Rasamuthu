<?php

namespace App\Modules\MasterData\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Read-only reference row (tax category, payment term, price list, customer category, sales
 * route): public ULID, code, name, active flag and the type-specific attributes a client
 * needs to choose one.
 *
 * @property Model $resource
 */
class LookupResource extends JsonResource
{
    /** Type-specific attributes included when the row has them. */
    private const EXTRA_ATTRIBUTES = ['description', 'due_days', 'is_credit', 'currency_code', 'prices_include_tax', 'is_default'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $attributes = $this->resource->getAttributes();
        $extra = [];
        foreach (self::EXTRA_ATTRIBUTES as $attribute) {
            if (array_key_exists($attribute, $attributes)) {
                $extra[$attribute] = $this->resource->getAttribute($attribute);
            }
        }

        return [
            'id' => (string) $this->resource->getAttribute('ulid'),
            'code' => $this->resource->getAttribute('code'),
            'name' => $this->resource->getAttribute('name'),
            ...$extra,
            'is_active' => (bool) $this->resource->getAttribute('is_active'),
        ];
    }
}
