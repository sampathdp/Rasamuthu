<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\RunsConcurrentWorkers;
use Tests\TestCase;

/**
 * Parallel PHP processes racing on master-data uniqueness and representative stock accounts.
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

    public function test_parallel_requests_create_exactly_one_stock_warehouse_per_representative(): void
    {
        $representative = $this->representative();

        $outcomes = $this->runWorkers('ensure-representative-warehouse', 6, fn (): array => ['sales_representative_id' => $representative->id]);

        $this->assertSame(6, array_sum(array_column($outcomes, 'ok')));
        $this->assertSame(1, DB::table('warehouses')->where('sales_representative_id', $representative->id)->count());
    }
}
