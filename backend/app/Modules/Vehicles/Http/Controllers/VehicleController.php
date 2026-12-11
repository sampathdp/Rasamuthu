<?php

namespace App\Modules\Vehicles\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Vehicles\Http\Requests\AssignVehicleRequest;
use App\Modules\Vehicles\Http\Requests\StoreVehicleRequest;
use App\Modules\Vehicles\Http\Requests\UpdateVehicleRequest;
use App\Modules\Vehicles\Http\Resources\VehicleAssignmentResource;
use App\Modules\Vehicles\Http\Resources\VehicleResource;
use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Vehicles\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Master Data - Vehicles
 */
class VehicleController extends Controller
{
    private const RELATIONS = ['branch', 'warehouse', 'currentAssignment'];

    public function __construct(private readonly VehicleService $vehicles) {}

    /**
     * List vehicles. "search" matches code, registration number, make and model.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'registration_number', 'vehicle_type', 'created_at'], [
            'status' => ['nullable', Rule::enum(MasterDataStatus::class)],
            'vehicle_type' => ['nullable', 'string', 'max:30'],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'is_assigned' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = Vehicle::query()->with(self::RELATIONS)
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['vehicle_type'] ?? null, fn ($q, string $type) => $q->where('vehicle_type', $type))
            ->when($validated['branch_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('branch', fn ($r) => $r->where('ulid', $ulid)))
            ->when(isset($validated['is_assigned']), fn ($q) => $request->boolean('is_assigned')
                ? $q->whereHas('assignments', fn ($a) => $a->whereNull('assigned_to'))
                : $q->whereDoesntHave('assignments', fn ($a) => $a->whereNull('assigned_to')));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'registration_number', 'make', 'model']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return VehicleResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreVehicleRequest $request): JsonResponse
    {
        return ApiResponse::success(new VehicleResource($this->vehicles->create($request->payload())->load(self::RELATIONS)), 201);
    }

    public function show(Vehicle $vehicle): VehicleResource
    {
        return new VehicleResource($vehicle->load(self::RELATIONS));
    }

    public function update(UpdateVehicleRequest $request, Vehicle $vehicle): VehicleResource
    {
        return new VehicleResource($this->vehicles->update($vehicle, $request->payload())->load(self::RELATIONS));
    }

    public function activate(Vehicle $vehicle): VehicleResource
    {
        return new VehicleResource($this->vehicles->setStatus($vehicle, MasterDataStatus::Active)->load(self::RELATIONS));
    }

    /**
     * Deactivate a vehicle. Refused with 409 VEHICLE_ASSIGNED while an assignment is open.
     */
    public function deactivate(Vehicle $vehicle): VehicleResource
    {
        return new VehicleResource($this->vehicles->setStatus($vehicle, MasterDataStatus::Inactive)->load(self::RELATIONS));
    }

    /**
     * Assignment history, newest first.
     */
    public function assignments(Request $request, Vehicle $vehicle): AnonymousResourceCollection
    {
        $validated = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:'.ListQuery::MAX_PER_PAGE]]);

        return VehicleAssignmentResource::collection(
            $vehicle->assignments()->with(['salesRepresentative', 'salesRoute'])->orderByDesc('assigned_from')->orderByDesc('id')
                ->paginate(ListQuery::perPage($validated)),
        );
    }

    /**
     * Assign the vehicle to a sales representative; the current assignment ends at the same moment.
     */
    public function assign(AssignVehicleRequest $request, Vehicle $vehicle): JsonResponse
    {
        $assignment = $this->vehicles->assign($vehicle, $request->payload());

        return ApiResponse::success(new VehicleAssignmentResource($assignment->load(['salesRepresentative', 'salesRoute'])), 201);
    }

    /**
     * End the open assignment.
     */
    public function unassign(Request $request, Vehicle $vehicle): VehicleAssignmentResource
    {
        $validated = $request->validate(['ended_at' => ['nullable', 'date']]);
        $assignment = $this->vehicles->endAssignment($vehicle, $validated['ended_at'] ?? null);

        return new VehicleAssignmentResource($assignment->load(['salesRepresentative', 'salesRoute']));
    }
}
