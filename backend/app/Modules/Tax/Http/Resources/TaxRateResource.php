<?php

namespace App\Modules\Tax\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Tax\Models\TaxRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A tax rate. "status" is pending or approved (only approved rates are used); "period_status"
 * is relative to today's business date: scheduled, current or expired.
 *
 * @mixin TaxRate
 */
class TaxRateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $today = BusinessClock::todayString();
        $from = $this->effective_from->toDateString();
        $to = $this->effective_to?->toDateString();

        return [
            'id' => $this->ulid,
            'tax_type' => PublicReference::of($this->taxType),
            'tax_category' => PublicReference::of($this->taxCategory),
            'rate' => (string) $this->rate,
            'effective_from' => $from,
            'effective_to' => $to,
            'status' => $this->isApproved() ? 'approved' : 'pending',
            'period_status' => $from > $today ? 'scheduled' : ($to !== null && $to < $today ? 'expired' : 'current'),
            'legal_reference' => $this->legal_reference,
            'notes' => $this->notes,
            'entered_by' => $this->whenLoaded('creator', fn () => $this->creator !== null ? ['id' => $this->creator->ulid, 'name' => $this->creator->name] : null),
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver !== null ? ['id' => $this->approver->ulid, 'name' => $this->approver->name] : null),
            'approved_at' => $this->approved_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
