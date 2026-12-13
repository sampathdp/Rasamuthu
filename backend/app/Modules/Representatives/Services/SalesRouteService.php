<?php

namespace App\Modules\Representatives\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Customers\Models\Customer;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Representatives\Models\CustomerRouteAssignment;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRoute;
use App\Modules\Representatives\Models\SalesRouteSchedule;
use App\Modules\Vehicles\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for sales routes, their visiting-day schedules and customer assignments.
 *
 * Schedule rules (checked under row locks on the representative, the vehicle and the route, so
 * two concurrent requests cannot both pass):
 * - a route is worked by at most one representative on a given weekday (ROUTE_DAY_CONFLICT);
 * - a representative works at most one route on a given weekday (REPRESENTATIVE_DAY_CONFLICT);
 * - a vehicle serves at most one representative on a given weekday (VEHICLE_DAY_CONFLICT).
 * The same representative may work different routes on different weekdays.
 *
 * Customer rules: a customer has at most one open route assignment. Moving a customer closes the
 * old assignment and opens a new one; nothing is deleted. customers.sales_route_id mirrors the
 * open assignment. Customer coordinates are neither needed nor used.
 */
class SalesRouteService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array{branch_id: int, code?: string|null, name: string, area?: string|null, description?: string|null}  $data
     */
    public function create(array $data): SalesRoute
    {
        return DB::transaction(function () use ($data): SalesRoute {
            $data = $this->numbers->withMasterCode($data, 'sales_route', 'sales_routes');
            $route = SalesRoute::query()->create($data + ['is_active' => true])->refresh();
            $this->auditLogger->record('sales_route_created', 'distribution', $route, newValues: $route->only(array_keys($data)));

            return $route;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SalesRoute $route, array $data): SalesRoute
    {
        return DB::transaction(function () use ($route, $data): SalesRoute {
            $route = $this->lockRoute($route);
            $route->fill($data);
            if ($route->isDirty()) {
                $this->auditLogger->recordModelChanges('sales_route_updated', 'distribution', $route);
                $route->save();
            }

            return $route;
        });
    }

    /**
     * Deactivation is refused while a schedule is still in force today or later, so a
     * representative is never left planned on an inactive route.
     */
    public function setActive(SalesRoute $route, bool $active): SalesRoute
    {
        return DB::transaction(function () use ($route, $active): SalesRoute {
            $route = $this->lockRoute($route);
            if ($route->is_active === $active) {
                return $route;
            }
            if (! $active) {
                $today = $this->today();
                $open = SalesRouteSchedule::query()->where('sales_route_id', $route->id)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
                    ->count();
                if ($open > 0) {
                    throw new BusinessRuleException('ROUTE_HAS_SCHEDULES', "Route {$route->code} still has {$open} visiting-day schedule(s) in force. End them before deactivating the route.", status: 409);
                }
            }

            $route->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'sales_route_activated' : 'sales_route_deactivated', 'distribution', $route);
            $route->save();

            return $route;
        });
    }

    /**
     * @param  array{day_of_week: int, sales_representative_id: int, vehicle_id?: int|null, effective_from?: string|null, effective_to?: string|null, notes?: string|null}  $data
     */
    public function addSchedule(SalesRoute $route, array $data): SalesRouteSchedule
    {
        return DB::transaction(function () use ($route, $data): SalesRouteSchedule {
            $route = $this->lockRoute($route);
            if (! $route->is_active) {
                throw new BusinessRuleException('ROUTE_NOT_ACTIVE', "Route {$route->code} is not active.", status: 409);
            }

            $representative = SalesRepresentative::query()->whereKey($data['sales_representative_id'])->lockForUpdate()->firstOrFail();
            if ($representative->status !== MasterDataStatus::Active->value) {
                throw new BusinessRuleException('REPRESENTATIVE_NOT_ACTIVE', "Sales representative {$representative->code} is not active.", status: 409);
            }

            $vehicle = null;
            if (! empty($data['vehicle_id'])) {
                $vehicle = Vehicle::query()->whereKey($data['vehicle_id'])->lockForUpdate()->firstOrFail();
                if ($vehicle->status !== MasterDataStatus::Active->value) {
                    throw new BusinessRuleException('VEHICLE_NOT_ACTIVE', "Vehicle {$vehicle->code} is not active.", status: 409);
                }
            }

            $day = (int) $data['day_of_week'];
            $from = $data['effective_from'] ?? $this->today();
            $to = $data['effective_to'] ?? null;
            if ($to !== null && $to < $from) {
                throw new BusinessRuleException('INVALID_PERIOD', 'effective_to must be on or after effective_from.');
            }

            $this->assertNoScheduleConflict($route, $day, $representative, $vehicle, $from, $to);

            $schedule = $route->schedules()->create([
                'day_of_week' => $day,
                'sales_representative_id' => $representative->id,
                'vehicle_id' => $vehicle?->id,
                'effective_from' => $from,
                'effective_to' => $to,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->auditLogger->record('sales_route_schedule_added', 'distribution', $route, newValues: [
                'day_of_week' => SalesRouteSchedule::DAY_NAMES[$day],
                'sales_representative' => $representative->code,
                'vehicle' => $vehicle?->code,
                'effective_from' => $from,
                'effective_to' => $to,
            ]);

            return $schedule;
        });
    }

    /**
     * Ends a schedule on the given date (default: today, or its start date if it starts later).
     */
    public function endSchedule(SalesRouteSchedule $schedule, ?string $endDate = null): SalesRouteSchedule
    {
        return DB::transaction(function () use ($schedule, $endDate): SalesRouteSchedule {
            $schedule = SalesRouteSchedule::query()->whereKey($schedule->id)->lockForUpdate()->firstOrFail();
            $start = $schedule->effective_from->toDateString();
            $end = $endDate ?? max($this->today(), $start);
            if ($end < $start) {
                throw new BusinessRuleException('INVALID_PERIOD', "The schedule starts on {$start}; it cannot end before that.");
            }
            $current = $schedule->effective_to?->toDateString();
            if ($current !== null && $current <= $end) {
                throw new BusinessRuleException('SCHEDULE_ALREADY_ENDED', "The schedule already ends on {$current}.", status: 409);
            }

            $schedule->fill(['effective_to' => $end, 'ended_at' => now(), 'ended_by' => Auth::id()]);
            $this->auditLogger->recordModelChanges('sales_route_schedule_ended', 'distribution', $schedule);
            $schedule->save();

            return $schedule;
        });
    }

    /**
     * Assigns customers to the route, appending them to the end of the visit order. Customers
     * already on this route are left unchanged; customers on another route are moved.
     *
     * @param  list<int>  $customerIds
     * @return array{assigned: int, moved: int, unchanged: int}
     */
    public function assignCustomers(SalesRoute $route, array $customerIds, ?string $reason = null): array
    {
        return DB::transaction(function () use ($route, $customerIds, $reason): array {
            $route = $this->lockRoute($route);
            if (! $route->is_active) {
                throw new BusinessRuleException('ROUTE_NOT_ACTIVE', "Route {$route->code} is not active.", status: 409);
            }

            $customers = Customer::query()->whereIn('id', array_unique($customerIds))->orderBy('id')->lockForUpdate()->get();
            $inactive = $customers->where('status', '!=', MasterDataStatus::Active->value)->pluck('code')->all();
            if ($inactive !== []) {
                throw new BusinessRuleException('CUSTOMER_NOT_ACTIVE', 'Inactive customers cannot be added to a route: '.implode(', ', $inactive).'.', ['customers' => $inactive]);
            }

            $result = ['assigned' => 0, 'moved' => 0, 'unchanged' => 0];
            $nextSequence = $this->maxSequence($route) + 1;
            foreach ($customers as $customer) {
                $open = $this->openAssignment($customer);
                if ($open !== null && $open->sales_route_id === $route->id) {
                    $result['unchanged']++;

                    continue;
                }
                $this->moveCustomer($customer, $open, $route, $nextSequence++, $reason);
                $result[$open === null ? 'assigned' : 'moved']++;
            }

            return $result;
        });
    }

    public function removeCustomer(SalesRoute $route, Customer $customer, ?string $reason = null): CustomerRouteAssignment
    {
        return DB::transaction(function () use ($route, $customer, $reason): CustomerRouteAssignment {
            $route = $this->lockRoute($route);
            $customer = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $open = $this->openAssignment($customer);
            if ($open === null || $open->sales_route_id !== $route->id) {
                throw new BusinessRuleException('CUSTOMER_NOT_ON_ROUTE', "Customer {$customer->code} is not assigned to route {$route->code}.", status: 409);
            }

            $this->closeAssignment($open, $reason ?? 'Removed from route');
            $customer->sales_route_id = null;
            $customer->saveQuietly();
            $this->resequence($route);

            $this->auditLogger->record('customer_route_removed', 'distribution', $customer,
                ['sales_route' => $route->code], ['sales_route' => null], $reason);

            return $open->refresh();
        });
    }

    /**
     * Sets the visit order. The list must contain exactly the customers currently on the route.
     *
     * @param  list<int>  $orderedCustomerIds
     */
    public function reorder(SalesRoute $route, array $orderedCustomerIds): void
    {
        DB::transaction(function () use ($route, $orderedCustomerIds): void {
            $route = $this->lockRoute($route);
            $open = CustomerRouteAssignment::query()->where('sales_route_id', $route->id)->whereNull('assigned_to')
                ->lockForUpdate()->get()->keyBy('customer_id');

            $requested = array_values(array_unique($orderedCustomerIds));
            $current = $open->keys()->all();
            sort($current);
            $sortedRequested = $requested;
            sort($sortedRequested);
            if (count($requested) !== count($orderedCustomerIds) || $sortedRequested !== $current) {
                throw new BusinessRuleException('ROUTE_SEQUENCE_MISMATCH', 'The visit order must list every customer currently on the route exactly once. Reload the route and try again.', status: 409);
            }

            $before = $open->sortBy('visit_sequence')->keys()->all();
            foreach ($requested as $index => $customerId) {
                $assignment = $open[$customerId];
                if ($assignment->visit_sequence !== $index + 1) {
                    $assignment->update(['visit_sequence' => $index + 1]);
                }
            }

            if ($before !== $requested) {
                $codes = Customer::query()->withTrashed()->whereIn('id', $requested)->pluck('code', 'id');
                $this->auditLogger->record('sales_route_customers_reordered', 'distribution', $route,
                    ['order' => array_map(fn (int $id) => $codes[$id] ?? $id, $before)],
                    ['order' => array_map(fn (int $id) => $codes[$id] ?? $id, $requested)]);
            }
        });
    }

    /**
     * Keeps the assignment history in step when a customer's route is changed through the
     * customer form (CustomerService). Must run inside the caller's transaction.
     */
    public function syncCustomerRoute(Customer $customer, ?int $previousRouteId, ?int $newRouteId): void
    {
        if ($previousRouteId === $newRouteId) {
            return;
        }

        $open = $this->openAssignment($customer);
        if ($newRouteId === null) {
            if ($open !== null) {
                $this->closeAssignment($open, 'Route cleared on customer record');
                $this->resequence(SalesRoute::query()->findOrFail($open->sales_route_id));
            }

            return;
        }

        $route = SalesRoute::query()->whereKey($newRouteId)->lockForUpdate()->firstOrFail();
        if ($open !== null && $open->sales_route_id === $route->id) {
            return;
        }
        $this->moveCustomer($customer, $open, $route, $this->maxSequence($route) + 1, 'Route changed on customer record', updateCustomer: false);
    }

    private function moveCustomer(Customer $customer, ?CustomerRouteAssignment $open, SalesRoute $route, int $sequence, ?string $reason, bool $updateCustomer = true): void
    {
        $previousRoute = null;
        if ($open !== null) {
            $previousRoute = SalesRoute::query()->find($open->sales_route_id);
            $this->closeAssignment($open, $reason ?? "Moved to route {$route->code}");
            if ($previousRoute !== null) {
                $this->resequence($previousRoute);
            }
        }

        CustomerRouteAssignment::query()->create([
            'customer_id' => $customer->id,
            'sales_route_id' => $route->id,
            'previous_sales_route_id' => $previousRoute?->id,
            'visit_sequence' => $sequence,
            'assigned_from' => now(),
            'assigned_by' => Auth::id(),
        ]);

        if ($updateCustomer) {
            $customer->sales_route_id = $route->id;
            $customer->saveQuietly();
        }

        $this->auditLogger->record('customer_route_assigned', 'distribution', $customer,
            ['sales_route' => $previousRoute?->code], ['sales_route' => $route->code, 'visit_sequence' => $sequence], $reason);
    }

    private function closeAssignment(CustomerRouteAssignment $assignment, string $reason): void
    {
        $assignment->update(['assigned_to' => now(), 'ended_by' => Auth::id(), 'end_reason' => mb_substr($reason, 0, 200)]);
    }

    /**
     * Closes gaps in the visit order after a customer leaves the route.
     */
    private function resequence(SalesRoute $route): void
    {
        $sequence = 0;
        CustomerRouteAssignment::query()->where('sales_route_id', $route->id)->whereNull('assigned_to')
            ->orderBy('visit_sequence')->orderBy('id')->get()
            ->each(function (CustomerRouteAssignment $assignment) use (&$sequence): void {
                $sequence++;
                if ($assignment->visit_sequence !== $sequence) {
                    $assignment->update(['visit_sequence' => $sequence]);
                }
            });
    }

    private function assertNoScheduleConflict(SalesRoute $route, int $day, SalesRepresentative $representative, ?Vehicle $vehicle, string $from, ?string $to): void
    {
        $base = fn () => SalesRouteSchedule::query()->with(['salesRoute', 'salesRepresentative'])
            ->where('day_of_week', $day)->overlapping($from, $to);
        $dayName = ucfirst(SalesRouteSchedule::DAY_NAMES[$day]);

        $routeConflict = $base()->where('sales_route_id', $route->id)->first();
        if ($routeConflict !== null) {
            throw new BusinessRuleException('ROUTE_DAY_CONFLICT',
                "Route {$route->code} is already worked by {$routeConflict->salesRepresentative->code} on {$dayName} in this period.",
                ['schedule_id' => $routeConflict->ulid], status: 409);
        }

        $representativeConflict = $base()->where('sales_representative_id', $representative->id)->first();
        if ($representativeConflict !== null) {
            throw new BusinessRuleException('REPRESENTATIVE_DAY_CONFLICT',
                "{$representative->code} already works route {$representativeConflict->salesRoute->code} on {$dayName} in this period.",
                ['schedule_id' => $representativeConflict->ulid], status: 409);
        }

        if ($vehicle !== null) {
            $vehicleConflict = $base()->where('vehicle_id', $vehicle->id)->where('sales_representative_id', '!=', $representative->id)->first();
            if ($vehicleConflict !== null) {
                throw new BusinessRuleException('VEHICLE_DAY_CONFLICT',
                    "Vehicle {$vehicle->code} is already used by {$vehicleConflict->salesRepresentative->code} on route {$vehicleConflict->salesRoute->code} on {$dayName} in this period.",
                    ['schedule_id' => $vehicleConflict->ulid], status: 409);
            }
        }
    }

    private function openAssignment(Customer $customer): ?CustomerRouteAssignment
    {
        return CustomerRouteAssignment::query()->where('customer_id', $customer->id)->whereNull('assigned_to')
            ->lockForUpdate()->first();
    }

    private function maxSequence(SalesRoute $route): int
    {
        return (int) CustomerRouteAssignment::query()->where('sales_route_id', $route->id)->whereNull('assigned_to')->max('visit_sequence');
    }

    private function lockRoute(SalesRoute $route): SalesRoute
    {
        return SalesRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
    }

    private function today(): string
    {
        return CarbonImmutable::now(BusinessClock::timezone())->toDateString();
    }
}
