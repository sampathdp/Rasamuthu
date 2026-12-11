<?php

namespace App\Modules\Tax\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Tax\Data\TaxCalculation;
use App\Modules\Tax\Data\TaxComponent;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Central tax calculation. No rate is hard-coded: rates come from tax_rates, selected by
 * tax category, document date (effective dating) and direction (sales/purchases).
 *
 * - Exclusive pricing: tax = round(taxable x rate / 100) per tax type, in calculation_order.
 * - Compound tax types are levied on net + previously calculated taxes.
 * - Inclusive pricing: the net amount is backed out of the gross; the final component absorbs
 *   the rounding difference so net + taxes always equals the gross exactly.
 *
 * Callers persist each TaxComponent (including tax_rate_id and rate) on the document line so
 * later rate changes never alter posted documents.
 *
 * Phase 2.2:
 * - Only APPROVED rates (tax_rates.approved_at set) are used; a pending rate never affects a
 *   calculation.
 * - A tax category marked requires_tax_rate fails with TAX_RATE_NOT_CONFIGURED when no
 *   approved rate is in effect, instead of silently producing zero tax. Categories without the
 *   flag (and lines without a category) keep the Phase 1 behaviour: no rate means no tax.
 * - No default rate exists anywhere: every rate comes from tax_rates.
 */
class TaxCalculator
{
    public const DIRECTION_SALES = 'sales';

    public const DIRECTION_PURCHASES = 'purchases';

    /** @var array<string, Collection<int, object>> */
    private array $rateCache = [];

    /** @var array<int, object|null> */
    private array $categoryCache = [];

    public function calculate(string $amount, ?int $taxCategoryId, string $date, bool $amountIncludesTax, string $direction = self::DIRECTION_SALES): TaxCalculation
    {
        $amount = Decimal::money($amount);
        $rates = $taxCategoryId === null ? collect() : $this->applicableRates($taxCategoryId, $date, $direction);

        if ($rates->isEmpty() && $taxCategoryId !== null && $this->requiresRate($taxCategoryId)) {
            throw new BusinessRuleException('TAX_RATE_NOT_CONFIGURED', "No approved tax rate is in effect on {$date} for tax category {$this->categoryCode($taxCategoryId)}, which requires one.", [
                'tax_category' => $this->categoryCode($taxCategoryId),
                'date' => $date,
                'direction' => $direction,
            ]);
        }

        if ($rates->isEmpty()) {
            return new TaxCalculation((string) $amount, '0.00', (string) $amount, []);
        }

        $net = $amountIncludesTax ? Decimal::money($amount->dividedBy($this->grossFactor($rates), 10, RoundingMode::HalfUp)) : $amount;

        $components = [];
        $taxTotal = BigDecimal::zero();
        foreach ($rates as $index => $rate) {
            $taxable = $rate->is_compound ? $net->plus($taxTotal) : $net;
            $tax = Decimal::money($taxable->multipliedBy($rate->rate)->dividedBy(100, 10, RoundingMode::HalfUp));

            if ($amountIncludesTax && $index === $rates->keys()->last()) {
                $tax = $amount->minus($net)->minus($taxTotal);
            }

            $taxTotal = $taxTotal->plus($tax);
            $components[] = new TaxComponent(
                (int) $rate->tax_type_id,
                (string) $rate->tax_type_code,
                (int) $rate->id,
                (string) Decimal::of($rate->rate)->toScale(4),
                (string) Decimal::money($taxable),
                (string) Decimal::money($tax),
                $rate->output_account_id !== null ? (int) $rate->output_account_id : null,
                $rate->input_account_id !== null ? (int) $rate->input_account_id : null,
                $rate->expense_account_id !== null ? (int) $rate->expense_account_id : null,
                (bool) $rate->is_recoverable,
            );
        }

        return new TaxCalculation(
            (string) Decimal::money($net),
            (string) Decimal::money($taxTotal),
            (string) Decimal::money($net->plus($taxTotal)),
            $components,
        );
    }

    /**
     * @return Collection<int, object>
     */
    public function applicableRates(int $taxCategoryId, string $date, string $direction): Collection
    {
        $cacheKey = "{$taxCategoryId}|{$date}|{$direction}";

        return $this->rateCache[$cacheKey] ??= DB::table('tax_rates as r')
            ->join('tax_types as t', 't.id', '=', 'r.tax_type_id')
            ->where('r.tax_category_id', $taxCategoryId)
            ->whereNotNull('r.approved_at')
            ->where('r.effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('r.effective_to')->orWhere('r.effective_to', '>=', $date))
            ->where('t.is_active', true)
            ->whereIn('t.applies_to', [$direction, 'both'])
            ->orderBy('t.calculation_order')
            ->orderBy('t.id')
            ->orderByDesc('r.effective_from')
            ->get(['r.id', 'r.ulid', 'r.rate', 'r.effective_from', 'r.effective_to', 't.calculation_order', 'r.tax_type_id', 't.code as tax_type_code', 't.is_compound', 't.is_recoverable',
                't.output_account_id', 't.input_account_id', 't.expense_account_id'])
            ->unique('tax_type_id')
            ->values();
    }

    public function flushCache(): void
    {
        $this->rateCache = [];
        $this->categoryCache = [];
    }

    public function requiresRate(int $taxCategoryId): bool
    {
        return (bool) ($this->category($taxCategoryId)->requires_tax_rate ?? false);
    }

    private function categoryCode(int $taxCategoryId): string
    {
        return (string) ($this->category($taxCategoryId)->code ?? "#{$taxCategoryId}");
    }

    private function category(int $taxCategoryId): ?object
    {
        if (! array_key_exists($taxCategoryId, $this->categoryCache)) {
            $this->categoryCache[$taxCategoryId] = DB::table('tax_categories')->where('id', $taxCategoryId)->first(['code', 'requires_tax_rate']);
        }

        return $this->categoryCache[$taxCategoryId];
    }

    /**
     * Gross amount produced by a net amount of 1 under the given rates.
     *
     * @param  Collection<int, object>  $rates
     */
    private function grossFactor(Collection $rates): BigDecimal
    {
        $taxes = BigDecimal::zero();
        foreach ($rates as $rate) {
            $base = $rate->is_compound ? BigDecimal::one()->plus($taxes) : BigDecimal::one();
            $taxes = $taxes->plus($base->multipliedBy($rate->rate)->dividedBy(100, 12, RoundingMode::HalfUp));
        }

        return BigDecimal::one()->plus($taxes);
    }
}
