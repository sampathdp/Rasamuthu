<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Pricing\Data\PriceResolution;
use App\Modules\Pricing\Services\PriceResolutionService;
use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Pricing - Price Lookup
 */
class PriceLookupController extends Controller
{
    private const EXPLANATIONS = [
        PriceResolution::RULE_DOCUMENT_PRICE_LIST => 'The price list given on the document was used.',
        PriceResolution::RULE_CUSTOMER_PRICE_LIST => "The customer's assigned price list was used.",
        PriceResolution::RULE_CUSTOMER_CATEGORY_PRICE_LIST => "The customer category's default price list was used.",
        PriceResolution::RULE_DEFAULT_PRICE_LIST => 'The default price list was used.',
        PriceResolution::RULE_DEFAULT_PRICE_LIST_FALLBACK => 'The selected price list had no price, so the default price list was used (fallback enabled).',
    ];

    public function __construct(
        private readonly PriceResolutionService $resolution,
        private readonly CustomerVisibility $visibility,
    ) {}

    /**
     * Effective selling price of a product on a date (today by default), with the rule that
     * produced it and every step considered. Works for past dates (historical lookup). A missing
     * price returns "found": false with the reason; it is never replaced by a default.
     */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'string', 'size:26'],
            'unit_id' => ['nullable', 'string', 'size:26'],
            'customer_id' => ['nullable', 'string', 'size:26'],
            'price_list_id' => ['nullable', 'string', 'size:26'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $product = Product::query()->where('ulid', $validated['product_id'])->first() ?? $this->notFound('product_id');
        $unit = isset($validated['unit_id'])
            ? (UnitOfMeasure::query()->where('ulid', $validated['unit_id'])->first() ?? $this->notFound('unit_id'))
            : UnitOfMeasure::query()->findOrFail($product->sales_unit_id ?? $product->base_unit_id);
        $customer = null;
        if (isset($validated['customer_id'])) {
            $customer = Customer::query()->where('ulid', $validated['customer_id'])->first();
            $user = $request->user();
            if ($customer === null || ! $user instanceof User || ! $this->visibility->canSee($user, $customer)) {
                $this->notFound('customer_id');
            }
        }
        $documentList = isset($validated['price_list_id'])
            ? (PriceList::query()->where('ulid', $validated['price_list_id'])->first() ?? $this->notFound('price_list_id'))
            : null;
        $date = $validated['date'] ?? BusinessClock::todayString();

        $result = $this->resolution->resolve((int) $product->id, (int) $unit->id, $date, $documentList?->id, $customer);
        $price = $result->price;

        return ApiResponse::success([
            'found' => $result->found(),
            'date' => $date,
            'product' => PublicReference::of($product),
            'unit' => PublicReference::of($unit),
            'customer' => PublicReference::of($customer),
            'price_list' => PublicReference::of($result->priceList),
            'price' => $price !== null && $result->priceList !== null ? [
                'id' => $price->ulid,
                'price' => (string) $price->price,
                'minimum_price' => (string) $price->minimum_price,
                'currency_code' => $result->priceList->currency_code,
                'prices_include_tax' => $result->priceList->prices_include_tax,
                'effective_from' => $price->effective_from->toDateString(),
                'effective_to' => $price->effective_to?->toDateString(),
            ] : null,
            'rule' => $result->rule,
            'explanation' => $result->rule !== null ? self::EXPLANATIONS[$result->rule] : 'No active price is configured for this product and unit on this date.',
            'steps' => $result->steps,
        ]);
    }

    private function notFound(string $field): never
    {
        throw new BusinessRuleException('NOT_FOUND', "The {$field} does not identify a record you can access.", ['field' => $field], 404);
    }
}
