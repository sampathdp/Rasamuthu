<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Pricing\Data\PriceResolution;
use App\Modules\Pricing\Models\DiscountLimit;
use App\Modules\Pricing\Services\DiscountPolicyService;
use App\Modules\Pricing\Services\PriceResolutionService;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Services\CreditControlService;
use App\Modules\Tax\Services\TaxCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Read-only commercial rules: the configuration in force, credit checks and product
 * eligibility. Nothing here changes data.
 *
 * @tags Commercial
 */
class CommercialController extends Controller
{
    /** Decisions the business has not taken yet; the system does not assume answers. */
    private const PENDING_DECISIONS = [
        'price_list_priority' => 'Whether the customer category price list is used and whether a missing price falls back to the default list.',
        'branch_pricing' => 'Whether prices differ by branch (not modelled).',
        'discount_limits' => 'Maximum discounts and who may exceed them.',
        'discount_and_free_issue_accounting' => 'Accounting treatment of discounts and free issues (Phase 1 treatment unchanged).',
        'credit_override_authority' => 'Who may exceed credit limits and up to what amount.',
        'credit_days_vs_payment_terms' => 'Whether credit days must equal the payment term due days.',
        'tax_rates' => 'Tax types, rates, effective dates, compounding (VAT on an SSCL-inclusive value) and product tax categories.',
        'tax_rate_approval' => 'Whether one person may enter and approve the same tax rate.',
    ];

    public function __construct(
        private readonly CreditControlService $credit,
        private readonly CustomerVisibility $visibility,
        private readonly PriceResolutionService $prices,
        private readonly TaxCalculator $taxes,
    ) {}

    /**
     * Commercial configuration in force: price resolution order and switches, discount-limit
     * and tax-approval settings, override permissions and the decisions still open.
     */
    public function configuration(): JsonResponse
    {
        $today = BusinessClock::todayString();

        return ApiResponse::success([
            'pricing' => [
                'resolution_order' => [
                    PriceResolution::RULE_DOCUMENT_PRICE_LIST,
                    PriceResolution::RULE_CUSTOMER_PRICE_LIST,
                    ...($this->prices->usesCustomerCategoryList() ? [PriceResolution::RULE_CUSTOMER_CATEGORY_PRICE_LIST] : []),
                    PriceResolution::RULE_DEFAULT_PRICE_LIST,
                ],
                'use_customer_category_price_list' => $this->prices->usesCustomerCategoryList(),
                'fall_back_to_default_price_list' => $this->prices->fallsBackToDefaultList(),
                'default_price_list' => PublicReference::of($this->prices->defaultPriceList()),
                'base_currency' => config('erp.base_currency'),
                'branch_pricing' => false,
            ],
            'discounts' => [
                'active_limits_today' => DiscountLimit::query()->where('is_active', true)->where('effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->count(),
                'enforcement' => 'Every applicable limit must be respected; with no applicable limit a discount is not restricted.',
                'override_permission' => DiscountPolicyService::OVERRIDE_PERMISSION,
            ],
            'credit' => [
                'checked_at' => 'posting of credit invoices',
                'exposure' => 'open receivables balance + invoice total',
                'override_permission' => CreditControlService::OVERRIDE_PERMISSION,
            ],
            'tax' => [
                'rates_require_approval' => true,
                'require_independent_approval' => (bool) config('erp.tax.require_independent_approval', true),
                'approved_rates' => DB::table('tax_rates')->whereNotNull('approved_at')->count(),
                'pending_rates' => DB::table('tax_rates')->whereNull('approved_at')->count(),
                'categories_requiring_rate' => DB::table('tax_categories')->where('requires_tax_rate', true)->pluck('code')->all(),
            ],
            'pending_business_decisions' => self::PENDING_DECISIONS,
        ]);
    }

    /**
     * Credit check for a proposed credit sale ("amount", default 0): limit, open balance,
     * exposure, decision (allowed / requires_override / not_allowed) and warnings.
     */
    public function creditCheck(Request $request, Customer $customer): JsonResponse
    {
        $validated = $request->validate(['amount' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999999999']]);
        $user = $request->user();
        if (! $user instanceof User || ! $this->visibility->canSee($user, $customer)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        return ApiResponse::success(['customer' => PublicReference::of($customer)]
            + $this->credit->evaluate($customer, (string) ($validated['amount'] ?? '0'), $user));
    }

    /**
     * Whether a product can be sold and purchased, whether it has a tax category, and whether a
     * selling price resolves on the date (for an optional customer).
     */
    public function productEligibility(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'string', 'size:26'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $date = $validated['date'] ?? BusinessClock::todayString();
        $customer = null;
        if (isset($validated['customer_id'])) {
            $customer = Customer::query()->where('ulid', $validated['customer_id'])->first();
            $user = $request->user();
            if ($customer === null || ! $user instanceof User || ! $this->visibility->canSee($user, $customer)) {
                throw new BusinessRuleException('NOT_FOUND', 'The customer_id does not identify a record you can access.', status: 404);
            }
        }

        $active = $product->status === MasterDataStatus::Active->value;
        $unitId = (int) ($product->sales_unit_id ?? $product->base_unit_id);
        $price = $this->prices->resolve((int) $product->id, $unitId, $date, null, $customer);
        $taxCategory = $product->taxCategory;

        $saleReasons = array_values(array_filter([
            $active ? null : 'PRODUCT_NOT_ACTIVE',
            $product->is_sellable ? null : 'PRODUCT_NOT_SELLABLE',
            $price->found() ? null : 'PRICE_NOT_FOUND',
            $customer !== null && $customer->status !== MasterDataStatus::Active->value ? 'CUSTOMER_NOT_ACTIVE' : null,
        ]));
        $warnings = [];
        if ($taxCategory === null) {
            $warnings[] = 'NO_TAX_CATEGORY';
        } elseif ($this->taxes->requiresRate((int) $taxCategory->id) && $this->taxes->applicableRates((int) $taxCategory->id, $date, TaxCalculator::DIRECTION_SALES)->isEmpty()) {
            $saleReasons[] = 'TAX_RATE_NOT_CONFIGURED';
        }

        return ApiResponse::success([
            'product' => PublicReference::of($product),
            'date' => $date,
            'customer' => PublicReference::of($customer),
            'can_sell' => $saleReasons === [],
            'sale_blocked_by' => $saleReasons,
            'can_purchase' => $active && $product->is_purchasable,
            'purchase_blocked_by' => array_values(array_filter([$active ? null : 'PRODUCT_NOT_ACTIVE', $product->is_purchasable ? null : 'PRODUCT_NOT_PURCHASABLE'])),
            'tax_category' => PublicReference::of($taxCategory),
            'price' => $price->found() && $price->price !== null ? [
                'price' => (string) $price->price->price,
                'price_list' => PublicReference::of($price->priceList),
                'rule' => $price->rule,
            ] : null,
            'warnings' => $warnings,
        ]);
    }
}
