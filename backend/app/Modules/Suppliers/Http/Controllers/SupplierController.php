<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Suppliers\Http\Requests\StoreSupplierRequest;
use App\Modules\Suppliers\Http\Requests\UpdateSupplierRequest;
use App\Modules\Suppliers\Http\Resources\SupplierResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Master Data - Suppliers
 */
class SupplierController extends Controller
{
    private const RELATIONS = ['paymentTerm', 'taxCategory', 'contacts', 'addresses'];

    public function __construct(private readonly SupplierService $suppliers) {}

    /**
     * List suppliers. "search" matches code, name, business name, phone and registration numbers.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'created_at'], [
            'status' => ['nullable', Rule::enum(MasterDataStatus::class)],
            'payment_term_id' => ['nullable', 'string', 'size:26'],
        ]));

        $query = Supplier::query()->with(self::RELATIONS)
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['payment_term_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('paymentTerm', fn ($r) => $r->where('ulid', $ulid)));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'business_name', 'phone', 'business_registration_number', 'vat_registration_number']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');

        return SupplierResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreSupplierRequest $request): JsonResponse
    {
        return ApiResponse::success(new SupplierResource($this->suppliers->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(Supplier $supplier): SupplierResource
    {
        return new SupplierResource($supplier->load(self::RELATIONS));
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier): SupplierResource
    {
        return new SupplierResource($this->suppliers->update($supplier, $request->payload())->load(self::RELATIONS));
    }

    public function activate(Supplier $supplier): SupplierResource
    {
        return new SupplierResource($this->suppliers->setStatus($supplier, MasterDataStatus::Active)->load(self::RELATIONS));
    }

    public function deactivate(Supplier $supplier): SupplierResource
    {
        return new SupplierResource($this->suppliers->setStatus($supplier, MasterDataStatus::Inactive)->load(self::RELATIONS));
    }
}
