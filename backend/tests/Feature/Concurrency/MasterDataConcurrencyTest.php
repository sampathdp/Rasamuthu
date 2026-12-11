<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\RunsConcurrentWorkers;
use Tests\TestCase;

/**
 * Parallel PHP processes racing on master-data uniqueness and vehicle assignment.
 */
#[Group('concurrency')]
class MasterDataConcurrencyTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, RunsConcurrentWorkers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCommittedDatabase();
        $this->setUpErp();
    }

    public function test_parallel_creation_with_the_same_code_yields_exactly_one_customer(): void
    {
        $outcomes = $this->runWorkers('create-customer', 8, fn (): array => ['code' => 'C-RACE', 'branch_id' => $this->branch->id]);

        $this->assertSame(1, array_sum(array_column($outcomes, 'ok')));
        $rejections = collect($outcomes)->flatMap(fn (array $o) => $o['rejected']);
        $this->assertCount(7, $rejections);
        $this->assertSame(['DUPLICATE_RECORD'], $rejections->unique()->values()->all());
        $this->assertSame(1, DB::table('customers')->where('code', 'C-RACE')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'customer_created')->count(), 'Rolled-back creations must leave no audit record.');
    }

    public function test_parallel_vehicle_assignments_leave_exactly_one_open_assignment(): void
    {
        $vehicle = $this->vehicle();
        $representative = $this->representative();

        $outcomes = $this->runWorkers('assign-vehicle', 6, fn (): array => ['vehicle_id' => $vehicle->id, 'sales_representative_id' => $representative->id]);

        $succeeded = array_sum(array_column($outcomes, 'ok'));
        $rejections = collect($outcomes)->flatMap(fn (array $o) => $o['rejected']);
        $this->assertSame(6, $succeeded + $rejections->count());
        $this->assertGreaterThanOrEqual(1, $succeeded);
        $this->assertSame([], $rejections->reject(fn (string $code): bool => $code === 'ASSIGNMENT_OVERLAP')->values()->all());

        $this->assertSame(1, DB::table('vehicle_assignments')->where('vehicle_id', $vehicle->id)->whereNull('assigned_to')->count());
        $this->assertSame($succeeded, DB::table('vehicle_assignments')->where('vehicle_id', $vehicle->id)->count());
        $overlaps = DB::selectOne(
            'SELECT COUNT(*) AS c FROM vehicle_assignments a JOIN vehicle_assignments b
               ON a.vehicle_id = b.vehicle_id AND a.id < b.id
              AND a.assigned_from < COALESCE(b.assigned_to, "9999-12-31") AND b.assigned_from < COALESCE(a.assigned_to, "9999-12-31")
            WHERE a.vehicle_id = ?',
            [$vehicle->id],
        );
        $this->assertSame(0, (int) $overlaps->c);
    }
}
