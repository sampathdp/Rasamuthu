<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Pricing\Data\PriceResolution;
use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\ProductPrice;
use Illuminate\Support\Facades\DB;

/**
 * Selling-price resolution with an explanation of the rule that produced the price.
 *
 * One price list is selected, in this fixed order (the order sales invoicing used in Phase 1):
 *  1. the price list given on the document;
 *  2. the customer's price list (customers.price_list_id);
 *  3. only when erp.pricing.use_customer_category_price_list is on: the customer category's
 *     default price list;
 *  4. the default price list (is_default).
 *
 * Inside the selected list the price is the ACTIVE record for the product and unit whose
 * effective window contains the date. When the selected list has no such price the result is
 * "not found", unless erp.pricing.fall_back_to_default_price_list is on, in which case the
 * default list is tried. An inactive list or a list in another currency is never used.
 *
 * Two active records whose windows both contain the date are ambiguous: the maintenance API
 * prevents them, and the resolver refuses to guess (PRICE_AMBIGUOUS).
 */
class PriceResolutionService
{
    public function resolve(int $productId, int $unitId, string $date, ?int $documentPriceListId = null, ?Customer $customer = null): PriceResolution
    {
        $steps = [];
        $selected = null;

        foreach ($this->candidates($documentPriceListId, $customer) as [$rule, $priceListId]) {
            if ($priceListId === null) {
                $steps[] = ['step' => $rule, 'price_list' => null, 'outcome' => $rule === PriceResolution::RULE_CUSTOMER_CATEGORY_PRICE_LIST && ! $this->usesCustomerCategoryList() ? 'disabled' : 'not_configured'];

                continue;
            }
            $selected = [$rule, PriceList::query()->find($priceListId)];
            break;
        }

        if ($selected === null || $selected[1] === null) {
            return new PriceResolution($date, null, null, null, $steps);
        }

        [$rule, $priceList] = $selected;
        $outcome = $this->priceInList($priceList, $productId, $unitId, $date);
        $steps[] = ['step' => $rule, 'price_list' => $priceList->code, 'outcome' => $outcome['outcome']];
        if ($outcome['price'] !== null) {
            return new PriceResolution($date, $outcome['price'], $priceList, $rule, $steps);
        }

        if ($rule !== PriceResolution::RULE_DEFAULT_PRICE_LIST && $this->fallsBackToDefaultList()) {
            $default = $this->defaultPriceList();
            if ($default !== null && $default->id !== $priceList->id) {
                $fallback = $this->priceInList($default, $productId, $unitId, $date);
                $steps[] = ['step' => PriceResolution::RULE_DEFAULT_PRICE_LIST_FALLBACK, 'price_list' => $default->code, 'outcome' => $fallback['outcome']];
                if ($fallback['price'] !== null) {
                    return new PriceResolution($date, $fallback['price'], $default, PriceResolution::RULE_DEFAULT_PRICE_LIST_FALLBACK, $steps);
                }
            }
        }

        return new PriceResolution($date, null, $priceList, null, $steps);
    }

    /**
     * The active price records of one list, product and unit whose windows contain the date.
     *
     * @return list<ProductPrice>
     */
    public function activePricesOn(int $priceListId, int $productId, int $unitId, string $date): array
    {
        return array_values(ProductPrice::query()
            ->where('price_list_id', $priceListId)
            ->where('product_id', $productId)
            ->where('unit_id', $unitId)
            ->where('is_active', true)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderBy('effective_from')
            ->get()
            ->all());
    }

    public function defaultPriceList(): ?PriceList
    {
        return PriceList::query()->where('is_default', true)->where('is_active', true)->orderBy('id')->first();
    }

    public function usesCustomerCategoryList(): bool
    {
        return (bool) config('erp.pricing.use_customer_category_price_list', false);
    }

    public function fallsBackToDefaultList(): bool
    {
        return (bool) config('erp.pricing.fall_back_to_default_price_list', false);
    }

    /**
     * @return list<array{0: string, 1: int|null}>
     */
    private function candidates(?int $documentPriceListId, ?Customer $customer): array
    {
        $categoryListId = null;
        if ($this->usesCustomerCategoryList() && $customer?->customer_category_id !== null) {
            $categoryListId = DB::table('customer_categories')->where('id', $customer->customer_category_id)->value('default_price_list_id');
        }

        return [
            [PriceResolution::RULE_DOCUMENT_PRICE_LIST, $documentPriceListId],
            [PriceResolution::RULE_CUSTOMER_PRICE_LIST, $customer?->price_list_id !== null ? (int) $customer->price_list_id : null],
            [PriceResolution::RULE_CUSTOMER_CATEGORY_PRICE_LIST, $categoryListId !== null ? (int) $categoryListId : null],
            [PriceResolution::RULE_DEFAULT_PRICE_LIST, $this->defaultPriceList()?->id],
        ];
    }

    /**
     * @return array{price: ProductPrice|null, outcome: string}
     */
    private function priceInList(PriceList $priceList, int $productId, int $unitId, string $date): array
    {
        if (! $priceList->is_active) {
            return ['price' => null, 'outcome' => 'price_list_inactive'];
        }
        if ($priceList->currency_code !== config('erp.base_currency')) {
            return ['price' => null, 'outcome' => 'currency_not_supported'];
        }

        $prices = $this->activePricesOn((int) $priceList->id, $productId, $unitId, $date);
        if (count($prices) > 1) {
            throw new BusinessRuleException('PRICE_AMBIGUOUS', "Price list {$priceList->code} has more than one active price for this product and unit on {$date}.", [
                'price_list' => $priceList->code,
                'price_ids' => array_map(fn (ProductPrice $price): string => $price->ulid, $prices),
            ], 409);
        }

        return $prices === [] ? ['price' => null, 'outcome' => 'no_price'] : ['price' => $prices[0], 'outcome' => 'price_found'];
    }
}
