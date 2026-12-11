<?php

namespace App\Modules\Tax\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Tax\Http\Requests\StoreTaxRateRequest;
use App\Modules\Tax\Http\Requests\UpdateTaxRateRequest;
use App\Modules\Tax\Http\Resources\TaxRateResource;
use App\Modules\Tax\Models\TaxRate;
use App\Modules\Tax\Services\TaxRateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Tax rates are entered by one user and approved by another; only approved rates are used in
 * calculations. No rate is seeded or assumed.
 *
 * @tags Tax - Tax Rates
 */
class TaxRateController extends Controller
{
    private const RELATIONS = ['taxType', 'taxCategory', 'creator', 'approver'];

    public function __construct(private readonly TaxRateService $rates) {}

    /**
     * List rates. "status" filters pending/approved; "effective_on" keeps rates whose period
     * contains that date.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['effective_from', 'created_at'], [
            'tax_type_id' => ['nullable', 'string', 'size:26'],
            'tax_category_id' => ['nullable', 'string', 'size:26'],
            'status' => ['nullable', 'in:pending,approved'],
            'effective_on' => ['nullable', 'date_format:Y-m-d'],
        ]));

        $query = TaxRate::query()->with(self::RELATIONS)
            ->when($validated['tax_type_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('taxType', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['tax_category_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('taxCategory', fn ($r) => $r->where('ulid', $ulid)))
            ->when(($validated['status'] ?? null) === 'pending', fn ($q) => $q->whereNull('approved_at'))
            ->when(($validated['status'] ?? null) === 'approved', fn ($q) => $q->whereNotNull('approved_at'))
            ->when($validated['effective_on'] ?? null, fn ($q, string $date) => $q->where('effective_from', '<=', $date)
                ->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $date)));
        ListQuery::sort($query, $validated['sort'] ?? null, '-effective_from');

        return TaxRateResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    /**
     * Enter a pending rate. Overlapping periods return 409 TAX_RATE_PERIOD_OVERLAP; a period that
     * already has documents of the category returns 409 TAX_PERIOD_HAS_DOCUMENTS.
     */
    public function store(StoreTaxRateRequest $request): JsonResponse
    {
        return ApiResponse::success(new TaxRateResource($this->rates->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(TaxRate $taxRate): TaxRateResource
    {
        return new TaxRateResource($taxRate->load(self::RELATIONS));
    }

    public function update(UpdateTaxRateRequest $request, TaxRate $taxRate): TaxRateResource
    {
        return new TaxRateResource($this->rates->update($taxRate, $request->validated(), $this->user($request))->load(self::RELATIONS));
    }

    /**
     * Delete a pending rate. Approved rates are never deleted (409 TAX_RATE_APPROVED).
     */
    public function destroy(TaxRate $taxRate): JsonResponse
    {
        $this->rates->delete($taxRate);

        return ApiResponse::success(['deleted' => true]);
    }

    /**
     * Approve a pending rate. The approver must not be the person who entered it
     * (403 TAX_RATE_SELF_APPROVAL).
     */
    public function approve(Request $request, TaxRate $taxRate): TaxRateResource
    {
        return new TaxRateResource($this->rates->approve($taxRate, $this->user($request))->load(self::RELATIONS));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
