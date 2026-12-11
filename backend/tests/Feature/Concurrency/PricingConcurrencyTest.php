<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsPricingFixtures;
use Tests\Concerns\RunsConcurrentWorkers;
use Tests\TestCase;

/**
 * Parallel PHP processes creating prices for one product. Prices are SYNTHETIC TEST FIXTURES.
 */
#[Group('concurrency')]
class PricingConcurrencyTest extends TestCase
{
    use BuildsErpFixtures, BuildsPricingFixtures, RunsConcurrentWorkers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCommittedDatabase();
        $this->setUpErp();
    }

    public function test_parallel_overlapping_prices_leave_exactly_one_active_price(): void
    {
        $product = $this->unpricedProduct();

        $outcomes = $this->runWorkers('create-price', 6, fn (int $worker): array => [
            'price_list_id' => $this->retailList()->id, 'product_id' => $product->id, 'unit_id' => $product->base_unit_id,
            'effective_from' => '2027-01-0'.($worker + 1), 'supersede' => false,
        ]);

        $this->assertSame(1, array_sum(array_column($outcomes, 'ok')));
        $this->assertSame(['PRICE_PERIOD_OVERLAP'], collect($outcomes)->flatMap(fn (array $o) => $o['rejected'])->unique()->values()->all());
        $this->assertSame(1, DB::table('product_prices')->where('product_id', $product->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'product_price_created')->count());
    }

    public function test_parallel_superseding_prices_never_leave_overlapping_periods(): void
    {
        $product = $this->unpricedProduct();
        $this->priceRecord($product, $this->retailList(), '90.0000', '2026-01-01');

        $outcomes = $this->runWorkers('create-price', 6, fn (int $worker): array => [
            'price_list_id' => $this->retailList()->id, 'product_id' => $product->id, 'unit_id' => $product->base_unit_id,
            'effective_from' => '2027-02-0'.($worker + 1), 'supersede' => true,
        ]);

        $this->assertGreaterThanOrEqual(1, array_sum(array_column($outcomes, 'ok')));
        $rows = DB::table('product_prices')->where('product_id', $product->id)->where('is_active', true)->orderBy('effective_from')->get();
        for ($i = 1; $i < $rows->count(); $i++) {
            $this->assertNotNull($rows[$i - 1]->effective_to);
            $this->assertLessThan($rows[$i]->effective_from, $rows[$i - 1]->effective_to, 'Active price periods overlap.');
        }
    }
}
