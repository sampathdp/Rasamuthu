<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Pricing\Http\Requests\DiscountCheckRequest;
use App\Modules\Pricing\Http\Requests\StoreDiscountLimitRequest;
use App\Modules\Pricing\Http\Requests\UpdateDiscountLimitRequest;
use App\Modules\Pricing\Http\Resources\DiscountLimitResource;
use App\Modules\Pricing\Models\DiscountLimit;
use App\Modules\Pricing\Services\DiscountLimitService;
use App\Modules\Pricing\Services\DiscountPolicyService;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Pricing - Discount Limits
 */
class DiscountLimitController extends Controller
{
    private const RELATIONS = ['product', 'customer', 'customerCategory'];

    public function __construct(
        private readonly DiscountLimitService $limits,
        private readonly DiscountPolicyService $policy,
    ) {}

    /**
     * List discount limits. "effective_on" keeps limits whose period contains that date.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'effective_from', 'created_at'], [
            'is_active' => ListQuery::BOOLEAN_FILTER,
            'product_id' => ['nullable', 'string', 'size:26'],
            'customer_id' => ['nullable', 'string', 'size:26'],
            'effective_on' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = DiscountLimit::query()->with(self::RELATIONS)
            ->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($validated['product_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('product', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['customer_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('customer', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['effective_on'] ?? null, fn ($q, string $date) => $q->where('effective_from', '<=', $date)
                ->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $date)));
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return DiscountLimitResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreDiscountLimitRequest $request): JsonResponse
    {
        return ApiResponse::success(new DiscountLimitResource($this->limits->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(DiscountLimit $discountLimit): DiscountLimitResource
    {
        return new DiscountLimitResource($discountLimit->load(self::RELATIONS));
    }

    public function update(UpdateDiscountLimitRequest $request, DiscountLimit $discountLimit): DiscountLimitResource
    {
        return new DiscountLimitResource($this->limits->update($discountLimit, $request->payload())->load(self::RELATIONS));
    }

    public function activate(DiscountLimit $discountLimit): DiscountLimitResource
    {
        return new DiscountLimitResource($this->limits->setActive($discountLimit, true)->load(self::RELATIONS));
    }

    public function deactivate(DiscountLimit $discountLimit): DiscountLimitResource
    {
        return new DiscountLimitResource($this->limits->setActive($discountLimit, false)->load(self::RELATIONS));
    }

    /**
     * Preview the discount-limit check that sales invoicing applies to one chargeable line.
     * "can_override" tells whether the caller may exceed the limits.
     */
    public function check(DiscountCheckRequest $request): JsonResponse
    {
        $data = $request->payload();
        $gross = Decimal::money($data['gross_amount']);
        $discount = isset($data['discount_amount'])
            ? Decimal::money($data['discount_amount'])
            : Decimal::money($gross->multipliedBy($data['discount_percent'])->dividedBy(100, 6, RoundingMode::HalfUp));
        $customer = isset($data['customer_id']) ? Customer::query()->find($data['customer_id']) : null;

        $check = $this->policy->check((string) $gross, (string) $discount, (int) $data['product_id'], $customer, $data['date'] ?? BusinessClock::todayString());
        $user = $request->user();

        return ApiResponse::success($check->toArray() + [
            'can_override' => $user instanceof User && $user->hasPermission(DiscountPolicyService::OVERRIDE_PERMISSION),
        ]);
    }
}
