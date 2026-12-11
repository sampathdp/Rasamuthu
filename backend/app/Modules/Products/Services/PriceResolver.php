<?php

namespace App\Modules\Products\Services;

use App\Modules\Customers\Models\Customer;
use App\Modules\Pricing\Services\PriceResolutionService;

/**
 * Phase 1 entry point used by sales invoicing. Resolution now lives in PriceResolutionService
 * (documented priority order, active records only, ambiguity rejected); this class keeps the
 * array shape the invoice service consumes.
 */
class PriceResolver
{
    public function __construct(private readonly PriceResolutionService $resolution) {}

    /**
     * @return array{price: string, minimum_price: string, includes_tax: bool, price_list_id: int}|null
     */
    public function resolve(int $productId, int $unitId, ?int $priceListId, string $date, ?Customer $customer = null): ?array
    {
        return $this->resolution->resolve($productId, $unitId, $date, $priceListId, $customer)->toResolverArray();
    }
}
