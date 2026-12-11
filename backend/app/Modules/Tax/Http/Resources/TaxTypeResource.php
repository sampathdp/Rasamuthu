<?php

namespace App\Modules\Tax\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Tax\Models\TaxType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxType
 */
class TaxTypeResource extends JsonResource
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
            'applies_to' => $this->applies_to,
            'is_recoverable' => $this->is_recoverable,
            'calculation_order' => $this->calculation_order,
            'is_compound' => $this->is_compound,
            'output_account' => $this->whenLoaded('outputAccount', fn () => PublicReference::of($this->outputAccount)),
            'input_account' => $this->whenLoaded('inputAccount', fn () => PublicReference::of($this->inputAccount)),
            'expense_account' => $this->whenLoaded('expenseAccount', fn () => PublicReference::of($this->expenseAccount)),
            'is_active' => $this->is_active,
            'notes' => $this->getAttribute('notes'),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
