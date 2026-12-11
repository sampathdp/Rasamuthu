<?php

namespace App\Modules\Pricing\Data;

use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\ProductPrice;

/**
 * Outcome of a selling-price lookup: the price record that applies (if any), the price list it
 * came from, the rule that selected it and every step that was considered, in order.
 */
final readonly class PriceResolution
{
    public const RULE_DOCUMENT_PRICE_LIST = 'document_price_list';

    public const RULE_CUSTOMER_PRICE_LIST = 'customer_price_list';

    public const RULE_CUSTOMER_CATEGORY_PRICE_LIST = 'customer_category_price_list';

    public const RULE_DEFAULT_PRICE_LIST = 'default_price_list';

    public const RULE_DEFAULT_PRICE_LIST_FALLBACK = 'default_price_list_fallback';

    /**
     * @param  list<array{step: string, price_list: string|null, outcome: string}>  $steps
     */
    public function __construct(
        public string $date,
        public ?ProductPrice $price,
        public ?PriceList $priceList,
        public ?string $rule,
        public array $steps,
    ) {}

    public function found(): bool
    {
        return $this->price !== null && $this->priceList !== null;
    }

    /**
     * Shape returned by the Phase 1 PriceResolver (used by sales invoicing).
     *
     * @return array{price: string, minimum_price: string, includes_tax: bool, price_list_id: int}|null
     */
    public function toResolverArray(): ?array
    {
        if ($this->price === null || $this->priceList === null) {
            return null;
        }

        return [
            'price' => (string) $this->price->price,
            'minimum_price' => (string) $this->price->minimum_price,
            'includes_tax' => (bool) $this->priceList->prices_include_tax,
            'price_list_id' => (int) $this->priceList->id,
        ];
    }
}
