<?php

namespace App\Modules\Representatives\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Representatives\Http\Requests\StoreSalesRepresentativeRequest;
use App\Modules\Representatives\Http\Requests\UpdateSalesRepresentativeRequest;
use App\Modules\Representatives\Http\Resources\SalesRepresentativeResource;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Services\SalesRepresentativeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Master Data - Sales Representatives
 */
class SalesRepresentativeController extends Controller
{
    private const RELATIONS = ['branch', 'user'];

    public function __construct(private readonly SalesRepresentativeService $representatives) {}

    /**
     * List representatives. "search" matches code, name and phone.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'joined_on', 'created_at'], [
            'status' => ['nullable', Rule::enum(MasterDataStatus::class)],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'has_user' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = SalesRepresentative::query()->with(self::RELATIONS)
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['branch_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('branch', fn ($r) => $r->where('ulid', $ulid)))
            ->when(isset($validated['has_user']), fn ($q) => $request->boolean('has_user') ? $q->whereNotNull('user_id') : $q->whereNull('user_id'));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'phone']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');

        return SalesRepresentativeResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreSalesRepresentativeRequest $request): JsonResponse
    {
        return ApiResponse::success(new SalesRepresentativeResource($this->representatives->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(SalesRepresentative $salesRepresentative): SalesRepresentativeResource
    {
        return new SalesRepresentativeResource($salesRepresentative->load(self::RELATIONS));
    }

    /**
     * Update a representative, including branch assignment and the linked user account.
     */
    public function update(UpdateSalesRepresentativeRequest $request, SalesRepresentative $salesRepresentative): SalesRepresentativeResource
    {
        return new SalesRepresentativeResource($this->representatives->update($salesRepresentative, $request->payload())->load(self::RELATIONS));
    }

    public function activate(SalesRepresentative $salesRepresentative): SalesRepresentativeResource
    {
        return new SalesRepresentativeResource($this->representatives->setStatus($salesRepresentative, MasterDataStatus::Active)->load(self::RELATIONS));
    }

    /**
     * Deactivate a representative. Refused with 409 REPRESENTATIVE_HAS_STOCK while their stock account still holds stock.
     */
    public function deactivate(SalesRepresentative $salesRepresentative): SalesRepresentativeResource
    {
        return new SalesRepresentativeResource($this->representatives->setStatus($salesRepresentative, MasterDataStatus::Inactive)->load(self::RELATIONS));
    }
}
