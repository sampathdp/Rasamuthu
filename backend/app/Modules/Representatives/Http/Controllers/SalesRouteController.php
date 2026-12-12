<?php

namespace App\Modules\Representatives\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Customers\Models\Customer;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Representatives\Http\Requests\StoreRouteScheduleRequest;
use App\Modules\Representatives\Http\Requests\StoreSalesRouteRequest;
use App\Modules\Representatives\Http\Resources\RouteCustomerResource;
use App\Modules\Representatives\Http\Resources\SalesRouteResource;
use App\Modules\Representatives\Http\Resources\SalesRouteScheduleResource;
use App\Modules\Representatives\Models\CustomerRouteAssignment;
use App\Modules\Representatives\Models\SalesRoute;
use App\Modules\Representatives\Models\SalesRouteSchedule;
use App\Modules\Representatives\Services\SalesRouteService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Route management: routes, visiting-day schedules (representative + vehicle per weekday) and
 * customer assignments with visit order. Administrative endpoints; the sales representative role
 * holds none of the distribution.routes.* permissions.
 *
 * @tags Distribution - Routes
 */
class SalesRouteController extends Controller
{
    private const SCHEDULE_RELATIONS = ['salesRoute', 'salesRepresentative', 'vehicle'];

    public function __construct(private readonly SalesRouteService $routes) {}

    /**
     * List routes. "search" matches code, name and area. "sales_representative_id" and
     * "day_of_week" filter on schedules in force today.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'area', 'created_at'], [
            'status' => ['nullable', 'in:active,inactive'],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'sales_representative_id' => ['nullable', 'string', 'size:26'],
            'day_of_week' => ['nullable', 'integer', 'between:1,7'],
        ]));
        $today = $this->today();

        $query = SalesRoute::query()
            ->with(['branch', 'schedules' => fn ($q) => $q->effectiveOn($today)->with(self::SCHEDULE_RELATIONS)->orderBy('day_of_week')])
            ->withCount('openCustomerAssignments')
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('is_active', $status === 'active'))
            ->when($validated['branch_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('branch', fn ($b) => $b->where('ulid', $ulid)))
            ->when($validated['sales_representative_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('schedules', fn ($s) => $s->effectiveOn($today)
                ->whereHas('salesRepresentative', fn ($r) => $r->where('ulid', $ulid))))
            ->when($validated['day_of_week'] ?? null, fn ($q, $day) => $q->whereHas('schedules', fn ($s) => $s->effectiveOn($today)->where('day_of_week', (int) $day)));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'area']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return SalesRouteResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreSalesRouteRequest $request): JsonResponse
    {
        /** @var array{branch_id: int, code: string, name: string, area?: string|null, description?: string|null} $data */
        $data = $request->payload();

        return ApiResponse::success($this->present($this->routes->create($data)), 201);
    }

    public function show(SalesRoute $salesRoute): SalesRouteResource
    {
        return $this->present($salesRoute);
    }

    public function update(StoreSalesRouteRequest $request, SalesRoute $salesRoute): SalesRouteResource
    {
        return $this->present($this->routes->update($salesRoute, $request->payload()));
    }

    public function activate(SalesRoute $salesRoute): SalesRouteResource
    {
        return $this->present($this->routes->setActive($salesRoute, true));
    }

    /**
     * Refused with 409 ROUTE_HAS_SCHEDULES while a visiting-day schedule is in force.
     */
    public function deactivate(SalesRoute $salesRoute): SalesRouteResource
    {
        return $this->present($this->routes->setActive($salesRoute, false));
    }

    /**
     * Visiting-day schedules of the route. By default only those in force today or later;
     * include_ended=1 returns the full history.
     */
    public function schedules(Request $request, SalesRoute $salesRoute): AnonymousResourceCollection
    {
        $request->validate(['include_ended' => ListQuery::BOOLEAN_FILTER]);

        return SalesRouteScheduleResource::collection($salesRoute->schedules()->with(self::SCHEDULE_RELATIONS)
            ->when(! $request->boolean('include_ended'), fn ($q) => $q->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $this->today())))
            ->orderBy('day_of_week')->orderByDesc('effective_from')->get());
    }

    /**
     * Plan a representative (and vehicle) on this route for a weekday. 409 on
     * ROUTE_DAY_CONFLICT, REPRESENTATIVE_DAY_CONFLICT or VEHICLE_DAY_CONFLICT.
     */
    public function addSchedule(StoreRouteScheduleRequest $request, SalesRoute $salesRoute): JsonResponse
    {
        $schedule = $this->routes->addSchedule($salesRoute, $request->payload());

        return ApiResponse::success(new SalesRouteScheduleResource($schedule->load(self::SCHEDULE_RELATIONS)), 201);
    }

    public function endSchedule(Request $request, SalesRouteSchedule $routeSchedule): SalesRouteScheduleResource
    {
        $validated = $request->validate(['effective_to' => ['nullable', 'date_format:Y-m-d']]);

        return new SalesRouteScheduleResource($this->routes->endSchedule($routeSchedule, $validated['effective_to'] ?? null)->load(self::SCHEDULE_RELATIONS));
    }

    /**
     * All schedules in force on a date (default today) for the assignment board, filterable by
     * weekday, representative and vehicle.
     */
    public function scheduleBoard(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'day_of_week' => ['nullable', 'integer', 'between:1,7'],
            'sales_representative_id' => ['nullable', 'string', 'size:26'],
            'vehicle_id' => ['nullable', 'string', 'size:26'],
        ]);

        return SalesRouteScheduleResource::collection(SalesRouteSchedule::query()->with(self::SCHEDULE_RELATIONS)
            ->effectiveOn($validated['date'] ?? $this->today())
            ->when($validated['day_of_week'] ?? null, fn ($q, $day) => $q->where('day_of_week', (int) $day))
            ->when($validated['sales_representative_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('salesRepresentative', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['vehicle_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('vehicle', fn ($v) => $v->where('ulid', $ulid)))
            ->orderBy('day_of_week')->orderBy('sales_route_id')->get());
    }

    /**
     * Customers currently on the route, in visit order.
     */
    public function customers(SalesRoute $salesRoute): AnonymousResourceCollection
    {
        return RouteCustomerResource::collection($salesRoute->openCustomerAssignments()
            ->with(['customer.addresses', 'assignedBy'])
            ->orderBy('visit_sequence')->get());
    }

    /**
     * Add customers (public ids) to the end of the visit order. Customers on another route are
     * moved; the old assignment is kept as history.
     */
    public function assignCustomers(Request $request, SalesRoute $salesRoute): JsonResponse
    {
        $validated = $request->validate([
            'customer_ids' => ['required', 'array', 'min:1', 'max:500'],
            'customer_ids.*' => ['required', 'string', 'size:26', 'distinct'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $ids = $this->customerIds($validated['customer_ids']);

        return ApiResponse::success($this->routes->assignCustomers($salesRoute, $ids, $validated['reason'] ?? null));
    }

    public function removeCustomer(Request $request, SalesRoute $salesRoute, Customer $customer): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->routes->removeCustomer($salesRoute, $customer, $validated['reason'] ?? null);

        return ApiResponse::success(['removed' => true]);
    }

    /**
     * Replace the visit order. customer_ids must list every customer on the route exactly once
     * (409 ROUTE_SEQUENCE_MISMATCH otherwise).
     */
    public function reorderCustomers(Request $request, SalesRoute $salesRoute): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'customer_ids' => ['present', 'array', 'max:2000'],
            'customer_ids.*' => ['required', 'string', 'size:26'],
        ]);
        $ulids = $validated['customer_ids'];
        $map = Customer::query()->withTrashed()->whereIn('ulid', $ulids)->pluck('id', 'ulid');
        $this->routes->reorder($salesRoute, array_map(fn (string $ulid): int => (int) ($map[$ulid] ?? 0), $ulids));

        return $this->customers($salesRoute);
    }

    /**
     * Assignment history of the route (customers added, moved away or removed), newest first.
     */
    public function customerHistory(Request $request, SalesRoute $salesRoute): AnonymousResourceCollection
    {
        $validated = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:'.ListQuery::MAX_PER_PAGE]]);

        return RouteCustomerResource::collection(CustomerRouteAssignment::query()
            ->where(fn ($q) => $q->where('sales_route_id', $salesRoute->id)->orWhere('previous_sales_route_id', $salesRoute->id))
            ->with(['customer.addresses', 'salesRoute', 'previousSalesRoute', 'assignedBy', 'endedBy'])
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(ListQuery::perPage($validated)));
    }

    /**
     * Route assignment history of one customer, newest first.
     */
    public function customerRouteHistory(Customer $customer): AnonymousResourceCollection
    {
        return RouteCustomerResource::collection(CustomerRouteAssignment::query()->where('customer_id', $customer->id)
            ->with(['customer.addresses', 'salesRoute', 'previousSalesRoute', 'assignedBy', 'endedBy'])
            ->orderByDesc('assigned_from')->orderByDesc('id')->get());
    }

    /**
     * Customers search for the assignment screen. assignment=unassigned (default) lists active
     * customers without a route; assignment=any lists every active customer with its route.
     * "search" matches code, name, phone and address city/line; "city" filters on address city.
     */
    public function customerSearch(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name'], [
            'assignment' => ['nullable', Rule::in(['unassigned', 'assigned', 'any'])],
            'city' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'exclude_route_id' => ['nullable', 'string', 'size:26'],
        ]));
        $assignment = $validated['assignment'] ?? 'unassigned';

        $query = Customer::query()->with(['addresses', 'salesRoute'])
            ->where('status', MasterDataStatus::Active->value)
            ->when($assignment === 'unassigned', fn ($q) => $q->whereNull('sales_route_id'))
            ->when($assignment === 'assigned', fn ($q) => $q->whereNotNull('sales_route_id'))
            ->when($validated['exclude_route_id'] ?? null, fn ($q, string $ulid) => $q->where(fn ($w) => $w->whereNull('sales_route_id')
                ->orWhereHas('salesRoute', fn ($r) => $r->where('ulid', '!=', $ulid))))
            ->when($validated['branch_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('branch', fn ($b) => $b->where('ulid', $ulid)))
            ->when($validated['city'] ?? null, fn ($q, string $city) => $q->whereHas('addresses', fn ($a) => $a->where('city', $city)));

        $term = trim((string) ($validated['search'] ?? ''));
        if ($term !== '') {
            $pattern = '%'.addcslashes($term, '\\%_').'%';
            $query->where(fn (Builder $w) => $w->where('code', 'like', $pattern)->orWhere('name', 'like', $pattern)
                ->orWhere('phone', 'like', $pattern)
                ->orWhereHas('addresses', fn ($a) => $a->where('city', 'like', $pattern)->orWhere('line1', 'like', $pattern)));
        }
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (Customer $customer): array => RouteCustomerResource::customerSummary($customer) + [
                'sales_route' => $customer->salesRoute === null ? null : ['id' => $customer->salesRoute->ulid, 'code' => $customer->salesRoute->code, 'name' => $customer->salesRoute->name],
            ])->all(),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /**
     * Distinct customer address cities, for the city/area filter.
     */
    public function customerCities(): JsonResponse
    {
        $cities = Customer::query()->join('customer_addresses as a', 'a.customer_id', '=', 'customers.id')
            ->whereNull('customers.deleted_at')->whereNotNull('a.city')->where('a.city', '<>', '')
            ->distinct()->orderBy('a.city')->limit(1000)->pluck('a.city');

        return ApiResponse::success($cities->values()->all());
    }

    private function present(SalesRoute $route): SalesRouteResource
    {
        $today = $this->today();

        return new SalesRouteResource($route->load(['branch', 'schedules' => fn ($q) => $q->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->with(self::SCHEDULE_RELATIONS)->orderBy('day_of_week')])
            ->loadCount('openCustomerAssignments'));
    }

    /**
     * @param  list<string>  $ulids
     * @return list<int>
     */
    private function customerIds(array $ulids): array
    {
        $map = Customer::query()->whereIn('ulid', $ulids)->pluck('id', 'ulid');
        $missing = array_values(array_diff($ulids, $map->keys()->all()));
        if ($missing !== []) {
            throw new BusinessRuleException('CUSTOMER_NOT_FOUND', 'Some customers were not found.', ['customer_ids' => $missing]);
        }

        return array_values(array_map('intval', $map->all()));
    }

    private function today(): string
    {
        return CarbonImmutable::now(BusinessClock::timezone())->toDateString();
    }
}
