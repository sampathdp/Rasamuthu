<?php

namespace App\Modules\Tax\Services;

use App\Modules\Core\Support\Decimal;
use App\Modules\Tax\Data\TaxComponent;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Writes the tax register (tax_transactions) for a posted document, aggregated per tax rate.
 * Reversals are recorded as negative rows linked to the reversal journal, never by editing.
 */
class TaxRecorder
{
    public const OUTPUT = 'output';

    public const INPUT = 'input';

    /**
     * @param  list<TaxComponent>  $components
     */
    public function record(
        array $components,
        string $direction,
        string $sourceType,
        int $sourceId,
        string $sourceReference,
        string $transactionDate,
        int $journalEntryId,
        ?int $customerId = null,
        ?int $supplierId = null,
        bool $negate = false,
    ): void {
        $grouped = [];
        foreach ($components as $component) {
            $key = $component->taxRateId;
            $grouped[$key] ??= ['component' => $component, 'taxable' => BigDecimal::zero(), 'tax' => BigDecimal::zero()];
            $grouped[$key]['taxable'] = $grouped[$key]['taxable']->plus($component->taxableAmount);
            $grouped[$key]['tax'] = $grouped[$key]['tax']->plus($component->taxAmount);
        }

        $rows = [];
        foreach ($grouped as $group) {
            $sign = $negate ? -1 : 1;
            $rows[] = [
                'tax_type_id' => $group['component']->taxTypeId,
                'tax_rate_id' => $group['component']->taxRateId,
                'direction' => $direction,
                'transaction_date' => $transactionDate,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_reference' => $sourceReference,
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'rate_applied' => $group['component']->rate,
                'taxable_amount' => (string) Decimal::money($group['taxable']->multipliedBy($sign)),
                'tax_amount' => (string) Decimal::money($group['tax']->multipliedBy($sign)),
                'journal_entry_id' => $journalEntryId,
                'created_at' => now(),
            ];
        }

        if ($rows !== []) {
            DB::table('tax_transactions')->insert($rows);
        }
    }
}
