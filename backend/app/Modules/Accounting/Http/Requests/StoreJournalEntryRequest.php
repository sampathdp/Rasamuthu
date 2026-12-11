<?php

namespace App\Modules\Accounting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreJournalEntryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'narration' => ['required', 'string', 'max:500'],
            /** Post immediately instead of saving a draft (requires accounting.journals.post). */
            'post' => ['boolean'],
            'lines' => ['required', 'array', 'min:2', 'max:500'],
            /** Account code from the chart of accounts. */
            'lines.*.account_code' => ['required', 'string', 'exists:accounts,code'],
            'lines.*.debit' => ['nullable', 'decimal:0,2', 'min:0'],
            'lines.*.credit' => ['nullable', 'decimal:0,2', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ];
    }
}
