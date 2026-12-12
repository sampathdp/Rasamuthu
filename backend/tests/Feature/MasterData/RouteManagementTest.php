<?php

namespace Tests\Feature\MasterData;

use App\Modules\Customers\Models\Customer;
use App\Modules\Representatives\Models\SalesRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class RouteManagementTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const MANAGE = ['distribution.routes.view', 'distribution.routes.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    private function createRoute(string $code = 'PND-01', string $name = 'Panadura Town'): SalesRoute
    {
        $id = $this->postJson('/api/v1/distribution/routes', [
            'code' => $code, 'name' => $name, 'area' => 'Panadura', 'branch_id' => $this->branch->ulid,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        return SalesRoute::query()->where('ulid', $id)->firstOrFail();
    }

    private function schedule(SalesRoute $route, int $day, string $repUlid, ?string $vehicleUlid = null): TestResponse
    {
        return $this->postJson("/api/v1/distribution/routes/{$route->ulid}/schedules", array_filter([
            'day_of_week' => $day, 'sales_representative_id' => $repUlid, 'vehicle_id' => $vehicleUlid,
        ]), ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_route_can_be_created_edited_listed_and_shown(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();

        $this->patchJson("/api/v1/distribution/routes/{$route->ulid}", ['name' => 'Panadura Central', 'description' => 'Main road shops'])
            ->assertOk()->assertJsonPath('data.name', 'Panadura Central')->assertJsonPath('data.status', 'active');

        $this->getJson('/api/v1/distribution/routes?search=Panadura')->assertOk()->assertJsonPath('data.0.code', 'PND-01');
        $this->getJson("/api/v1/distribution/routes/{$route->ulid}")->assertOk()->assertJsonPath('data.customer_count', 0);
        $this->assertAudited('sales_route_created', $route->id);
    }

    public function test_route_code_must_be_unique(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $this->createRoute();

        $this->postJson('/api/v1/distribution/routes', ['code' => 'PND-01', 'name' => 'Dup', 'branch_id' => $this->branch->ulid], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors(['code'], 'error.details');
    }

    public function test_same_representative_can_work_different_routes_on_different_days(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $rep = $this->representative();
        $monday = $this->createRoute('PND', 'Panadura Town');
        $tuesday = $this->createRoute('MRT', 'Moratuwa');

        $this->schedule($monday, 1, $rep->ulid)->assertCreated()->assertJsonPath('data.day_name', 'monday');
        $this->schedule($tuesday, 2, $rep->ulid)->assertCreated();

        $this->getJson("/api/v1/distribution/route-schedules?sales_representative_id={$rep->ulid}")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_representative_cannot_work_two_routes_on_the_same_day(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $rep = $this->representative();
        $this->schedule($this->createRoute('PND'), 1, $rep->ulid)->assertCreated();

        $this->schedule($this->createRoute('MRT'), 1, $rep->ulid)->assertStatus(409)->assertJsonPath('error.code', 'REPRESENTATIVE_DAY_CONFLICT');
    }

    public function test_route_cannot_have_two_representatives_on_the_same_day(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();
        $this->schedule($route, 3, $this->representative()->ulid)->assertCreated();

        $this->schedule($route, 3, $this->representative()->ulid)->assertStatus(409)->assertJsonPath('error.code', 'ROUTE_DAY_CONFLICT');
    }

    public function test_vehicle_cannot_serve_two_representatives_on_the_same_day(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $vehicle = $this->vehicle();
        $this->schedule($this->createRoute('PND'), 4, $this->representative()->ulid, $vehicle->ulid)->assertCreated();

        $this->schedule($this->createRoute('HOR'), 4, $this->representative()->ulid, $vehicle->ulid)
            ->assertStatus(409)->assertJsonPath('error.code', 'VEHICLE_DAY_CONFLICT');
        $this->schedule($this->createRoute('BDG'), 5, $this->representative()->ulid, $vehicle->ulid)->assertCreated();
    }

    public function test_ended_schedule_frees_the_day_for_a_later_period(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $rep = $this->representative();
        $route = $this->createRoute();
        $scheduleId = $this->schedule($route, 1, $rep->ulid)->json('data.id');

        $this->postJson("/api/v1/distribution/route-schedules/{$scheduleId}/end", ['effective_to' => now('Asia/Colombo')->toDateString()])
            ->assertOk()->assertJsonPath('data.effective_to', now('Asia/Colombo')->toDateString());

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/schedules", [
            'day_of_week' => 1, 'sales_representative_id' => $this->representative()->ulid,
            'effective_from' => now('Asia/Colombo')->addDay()->toDateString(),
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(2, DB::table('sales_route_schedules')->where('sales_route_id', $route->id)->count(), 'Ended schedules are kept.');
    }

    public function test_route_with_schedules_in_force_cannot_be_deactivated_until_they_end(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();
        $tenDaysAgo = now('Asia/Colombo')->subDays(10)->toDateString();
        $scheduleId = $this->postJson("/api/v1/distribution/routes/{$route->ulid}/schedules", [
            'day_of_week' => 1, 'sales_representative_id' => $this->representative()->ulid, 'effective_from' => $tenDaysAgo,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/deactivate")->assertStatus(409)->assertJsonPath('error.code', 'ROUTE_HAS_SCHEDULES');

        $this->postJson("/api/v1/distribution/route-schedules/{$scheduleId}/end", ['effective_to' => now('Asia/Colombo')->subDays(11)->toDateString()])
            ->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_PERIOD');
        $this->postJson("/api/v1/distribution/route-schedules/{$scheduleId}/end", ['effective_to' => now('Asia/Colombo')->subDay()->toDateString()])->assertOk();
        $this->postJson("/api/v1/distribution/route-schedules/{$scheduleId}/end")->assertStatus(409)->assertJsonPath('error.code', 'SCHEDULE_ALREADY_ENDED');

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/activate")->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_customers_are_assigned_in_visit_order_without_coordinates(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();
        $a = $this->customer(['latitude' => null, 'longitude' => null]);
        $b = $this->customer();

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [$a->ulid, $b->ulid]])
            ->assertOk()->assertJsonPath('data.assigned', 2);

        $list = $this->getJson("/api/v1/distribution/routes/{$route->ulid}/customers")->assertOk();
        $this->assertSame([1, 2], array_column($list->json('data'), 'visit_sequence'));
        $this->assertArrayNotHasKey('latitude', $list->json('data.0.customer'));
        $this->assertSame($route->id, (int) $a->fresh()->sales_route_id);

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [$a->ulid]])
            ->assertOk()->assertJsonPath('data.unchanged', 1);
    }

    public function test_moving_a_customer_keeps_history_and_resequences_the_old_route(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $from = $this->createRoute('PND');
        $to = $this->createRoute('MRT');
        [$a, $b, $c] = [$this->customer(), $this->customer(), $this->customer()];
        $this->postJson("/api/v1/distribution/routes/{$from->ulid}/customers", ['customer_ids' => [$a->ulid, $b->ulid, $c->ulid]]);

        $this->postJson("/api/v1/distribution/routes/{$to->ulid}/customers", ['customer_ids' => [$a->ulid], 'reason' => 'Area change'])
            ->assertOk()->assertJsonPath('data.moved', 1);

        $this->assertSame($to->id, (int) $a->fresh()->sales_route_id);
        $remaining = $this->getJson("/api/v1/distribution/routes/{$from->ulid}/customers")->json('data');
        $this->assertSame([$b->ulid, $c->ulid], array_column(array_column($remaining, 'customer'), 'id'));
        $this->assertSame([1, 2], array_column($remaining, 'visit_sequence'));

        $history = $this->getJson("/api/v1/distribution/customers/{$a->ulid}/route-history")->assertOk()->json('data');
        $this->assertCount(2, $history);
        $this->assertSame('PND', $history[0]['previous_sales_route']['code']);
        $this->assertNotNull($history[1]['assigned_to']);
        $this->assertSame('Area change', $history[1]['end_reason']);
        $this->assertAudited('customer_route_assigned', $a->id);
    }

    public function test_customer_can_be_removed_and_is_then_unassigned(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();
        $customer = $this->customer();
        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [$customer->ulid]]);

        $this->deleteJson("/api/v1/distribution/routes/{$route->ulid}/customers/{$customer->ulid}")->assertOk();

        $this->assertNull($customer->fresh()->sales_route_id);
        $unassigned = $this->getJson('/api/v1/distribution/route-customers?assignment=unassigned&search='.$customer->code)->assertOk()->json('data');
        $this->assertSame([$customer->ulid], array_column($unassigned, 'id'));
        $this->assertSame(1, DB::table('customer_route_assignments')->where('customer_id', $customer->id)->whereNotNull('assigned_to')->count());
        $this->deleteJson("/api/v1/distribution/routes/{$route->ulid}/customers/{$customer->ulid}")->assertStatus(409);
    }

    public function test_visit_order_can_be_changed_only_with_the_complete_customer_list(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();
        [$a, $b, $c] = [$this->customer(), $this->customer(), $this->customer()];
        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [$a->ulid, $b->ulid, $c->ulid]]);

        $this->putJson("/api/v1/distribution/routes/{$route->ulid}/customers/sequence", ['customer_ids' => [$c->ulid, $a->ulid]])
            ->assertStatus(409)->assertJsonPath('error.code', 'ROUTE_SEQUENCE_MISMATCH');

        $reordered = $this->putJson("/api/v1/distribution/routes/{$route->ulid}/customers/sequence", ['customer_ids' => [$c->ulid, $a->ulid, $b->ulid]])->assertOk();
        $this->assertSame([$c->ulid, $a->ulid, $b->ulid], array_column(array_column($reordered->json('data'), 'customer'), 'id'));
    }

    public function test_inactive_customers_and_inactive_routes_are_refused(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->createRoute();
        $inactive = $this->customer(['status' => 'inactive']);

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [$inactive->ulid]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'CUSTOMER_NOT_ACTIVE');

        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/deactivate")->assertOk();
        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [$this->customer()->ulid]])
            ->assertStatus(409)->assertJsonPath('error.code', 'ROUTE_NOT_ACTIVE');
    }

    public function test_changing_the_route_on_the_customer_record_is_recorded_in_route_history(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'master_data.customers.view', 'master_data.customers.view_all', 'master_data.customers.update']);
        $route = $this->createRoute();
        $customer = $this->customer();

        $this->patchJson("/api/v1/master-data/customers/{$customer->ulid}", ['sales_route_id' => $route->ulid])->assertOk();

        $this->getJson("/api/v1/distribution/routes/{$route->ulid}/customers")->assertOk()->assertJsonPath('data.0.customer.id', $customer->ulid);
    }

    public function test_sales_representatives_cannot_manage_or_view_routes(): void
    {
        $route = SalesRoute::query()->create(['branch_id' => $this->branch->id, 'code' => 'X1', 'name' => 'X', 'is_active' => true]);
        $this->actingWithPermissions(['master_data.customers.view', 'sales.invoices.view', 'mobile.sync']);

        $this->getJson('/api/v1/distribution/routes')->assertForbidden();
        $this->postJson("/api/v1/distribution/routes/{$route->ulid}/customers", ['customer_ids' => [Customer::factory()->create(['branch_id' => $this->branch->id])->ulid]])->assertForbidden();
    }
}
