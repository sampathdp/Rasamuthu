<?php

namespace App\Modules\Tax\Services;

use App\Modules\Core\Support\Decimal;
use App\Modules\Tax\Models\TaxCategory;
use App\Modules\Tax\Models\TaxType;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the tax configuration: which approved rates are in effect on a date, and a
 * transparent preview of a calculation. Both read exactly what TaxCalculator uses.
 */
class TaxConfigurationService
{
    public const STATUS_CONFIGURED = 'configured';

    public const STATUS_NOT_CONFIGURED = 'rate_required_but_missing';

    public const STATUS_NO_RATE = 'no_rate_in_effect';

    public const STATUS_NO_CATEGORY = 'no_tax_category';

    public const ROUNDING_RULE = 'Each tax component is rounded HALF_UP to 2 decimals. Exclusive amounts: tax = taxable x rate / 100. '
        .'Inclusive amounts: the net is derived from the gross with the combined factor and the last component absorbs the rounding, so net + tax = gross exactly.';

    public function __construct(private readonly TaxCalculator $calculator) {}

    /**
     * Per active tax category: the approved rates in effect on the date for the direction.
     *
     * @return list<array<string, mixed>>
     */
    public function configurationOn(string $date, string $direction): array
    {
        $pending = DB::table('tax_rates')->whereNull('approved_at')
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->groupBy('tax_category_id')->selectRaw('tax_category_id, COUNT(*) AS c')->pluck('c', 'tax_category_id');

        return TaxCategory::query()->where('is_active', true)->orderBy('code')->get()
            ->map(function (TaxCategory $category) use ($date, $direction, $pending): array {
                $rates = $this->calculator->applicableRates((int) $category->id, $date, $direction);

                return [
                    'tax_category' => ['id' => $category->ulid, 'code' => $category->code, 'name' => $category->name],
                    'requires_tax_rate' => $category->requires_tax_rate,
                    'status' => $rates->isNotEmpty() ? self::STATUS_CONFIGURED : ($category->requires_tax_rate ? self::STATUS_NOT_CONFIGURED : self::STATUS_NO_RATE),
                    'rates' => $rates->map(fn (object $rate): array => $this->describeRate($rate))->values()->all(),
                    'pending_rates_in_effect_on_date' => (int) ($pending[$category->id] ?? 0),
                ];
            })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(string $amount, ?TaxCategory $category, string $date, bool $amountIncludesTax, string $direction): array
    {
        $calculation = $this->calculator->calculate($amount, $category?->id, $date, $amountIncludesTax, $direction);
        $rates = $category !== null ? $this->calculator->applicableRates((int) $category->id, $date, $direction)->keyBy('id') : collect();

        $previousTaxes = false;
        $components = [];
        foreach ($calculation->components as $component) {
            $rate = $rates->get($component->taxRateId);
            $isCompound = (bool) ($rate->is_compound ?? false);
            $components[] = $this->describeRate($rate) + [
                'taxable_basis' => $isCompound && $previousTaxes ? 'net_plus_previous_taxes' : 'net',
                'taxable_amount' => $component->taxableAmount,
                'tax_amount' => $component->taxAmount,
            ];
            $previousTaxes = true;
        }

        return [
            'date' => $date,
            'direction' => $direction,
            'amount' => (string) Decimal::money($amount),
            'amount_includes_tax' => $amountIncludesTax,
            'tax_category' => $category !== null ? ['id' => $category->ulid, 'code' => $category->code, 'name' => $category->name] : null,
            'requires_tax_rate' => $category !== null && $category->requires_tax_rate,
            'status' => $category === null ? self::STATUS_NO_CATEGORY : ($components !== [] ? self::STATUS_CONFIGURED : self::STATUS_NO_RATE),
            'net_amount' => $calculation->netAmount,
            'tax_amount' => $calculation->taxAmount,
            'gross_amount' => $calculation->grossAmount,
            'components' => $components,
            'rounding' => self::ROUNDING_RULE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeRate(object $rate): array
    {
        $type = TaxType::query()->find($rate->tax_type_id);

        return [
            'tax_type' => ['id' => $type?->ulid, 'code' => $rate->tax_type_code, 'name' => $type?->name],
            'tax_rate_id' => $rate->ulid,
            'rate' => (string) Decimal::of($rate->rate)->toScale(4),
            'calculation_order' => (int) $rate->calculation_order,
            'is_compound' => (bool) $rate->is_compound,
            'effective_from' => (string) $rate->effective_from,
            'effective_to' => $rate->effective_to !== null ? (string) $rate->effective_to : null,
        ];
    }
}
