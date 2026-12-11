<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JournalEntry
 */
class JournalEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'entry_number' => $this->entry_number,
            'entry_date' => $this->entry_date->toDateString(),
            'journal_source' => $this->journal_source->value,
            'source_type' => $this->source_type,
            'source_reference' => $this->source_reference,
            'narration' => $this->narration,
            'status' => $this->status->value,
            'total_debit' => (string) $this->total_debit,
            'total_credit' => (string) $this->total_credit,
            'currency_code' => $this->currency_code,
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'reversed_at' => $this->reversed_at?->toIso8601ZuluString(),
            'reversal_reason' => $this->reversal_reason,
            'reversal_of' => $this->whenLoaded('reversalOf', fn () => $this->reversalOf?->entry_number),
            'reversed_by' => $this->whenLoaded('reversedBy', fn () => $this->reversedBy?->entry_number),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($line): array => [
                'line_number' => $line->line_number,
                'account_code' => $line->account->code,
                'account_name' => $line->account->name,
                'debit' => (string) $line->debit,
                'credit' => (string) $line->credit,
                'description' => $line->description,
            ])),
        ];
    }
}
