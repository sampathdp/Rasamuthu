<?php

namespace Tests\Feature\Platform;

use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Sales\Services\SalesInvoiceService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class DatabaseIntegrityTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_schema_uses_innodb_and_never_floating_point_types(): void
    {
        $nonInnoDb = DB::table('information_schema.tables')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_type', 'BASE TABLE')
            ->where('engine', '<>', 'InnoDB')
            ->pluck('table_name');
        $this->assertSame([], $nonInnoDb->all());

        $floats = DB::table('information_schema.columns')
            ->whereRaw('table_schema = DATABASE()')
            ->whereIn('data_type', ['float', 'double', 'real'])
            ->get(['table_name', 'column_name']);
        $this->assertSame([], $floats->all(), 'Floating point columns found.');
    }

    public function test_money_and_quantity_columns_have_the_documented_precision(): void
    {
        $columns = collect(DB::select(<<<'SQL'
            SELECT table_name AS t, column_name AS c, numeric_precision AS p, numeric_scale AS s
            FROM information_schema.columns
            WHERE table_schema = DATABASE() AND data_type = 'decimal'
        SQL))->keyBy(fn ($row) => "{$row->t}.{$row->c}");

        $expectations = [
            'journal_entry_lines.debit' => [18, 2], 'journal_entry_lines.credit' => [18, 2],
            'sales_invoices.grand_total' => [18, 2], 'customer_receipts.total_amount' => [18, 2],
            'stock_movements.quantity' => [18, 4], 'stock_movements.unit_cost' => [18, 6],
            'inventory_valuations.total_value' => [20, 4], 'tax_rates.rate' => [9, 4],
            'product_units.factor_to_base' => [20, 8], 'product_prices.price' => [18, 4],
        ];

        foreach ($expectations as $column => [$precision, $scale]) {
            $this->assertTrue($columns->has($column), "{$column} is not a DECIMAL column.");
            $this->assertSame([$precision, $scale], [(int) $columns[$column]->p, (int) $columns[$column]->s], $column);
        }
    }

    public function test_every_foreign_key_column_is_indexed_and_references_exist(): void
    {
        $foreignKeys = DB::select(<<<'SQL'
            SELECT k.table_name AS t, k.column_name AS c, k.referenced_table_name AS rt
            FROM information_schema.key_column_usage k
            WHERE k.table_schema = DATABASE() AND k.referenced_table_name IS NOT NULL
        SQL);

        $this->assertGreaterThan(150, count($foreignKeys));

        $unindexed = collect($foreignKeys)->reject(fn ($fk): bool => DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $fk->t)
            ->where('column_name', $fk->c)
            ->where('seq_in_index', 1)
            ->exists());
        $this->assertSame([], $unindexed->map(fn ($fk) => "{$fk->t}.{$fk->c}")->values()->all());
    }

    public function test_referenced_master_data_cannot_be_deleted(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $customer = $this->customer();
        $this->receiveStock($product, $warehouse, '5', '10');
        app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '1']], 'cash'));

        foreach ([['customers', $customer->id], ['products', $product->id], ['warehouses', $warehouse->id], ['accounts', $this->accountId('4010')]] as [$table, $id]) {
            try {
                DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
                $this->fail("{$table} row in use was deleted.");
            } catch (QueryException $exception) {
                $this->assertSame('23000', $exception->getCode(), $table);
            }
        }
    }

    public function test_check_constraints_reject_invalid_rows(): void
    {
        $cases = [
            fn () => DB::table('financial_years')->insert(['company_id' => $this->company->id, 'code' => 'BAD', 'start_date' => '2030-01-01', 'end_date' => '2029-01-01', 'created_at' => now(), 'updated_at' => now()]),
            fn () => DB::table('customers')->where('id', $this->customer()->id)->update(['credit_limit' => -1]),
            fn () => DB::table('tax_rates')->insert(['ulid' => (string) Str::ulid(), 'tax_type_id' => 1, 'tax_category_id' => 1, 'rate' => 150, 'effective_from' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]),
        ];

        foreach ($cases as $index => $case) {
            try {
                DB::transaction($case);
                $this->fail("Check constraint case #{$index} was accepted.");
            } catch (QueryException $exception) {
                $this->assertContains($exception->errorInfo[1], [3819, 1264], "Case #{$index}: {$exception->getMessage()}");
            }
        }
    }

    public function test_financial_history_tables_are_append_only(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '5', '10');
        $customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '1000.00']);
        app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '1']]));

        foreach (['audit_logs', 'customer_ledger_entries', 'stock_movements'] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), $table);
            foreach (['update', 'delete'] as $operation) {
                try {
                    DB::transaction(fn () => $operation === 'update'
                        ? DB::table($table)->update(['created_at' => now()->subYear()])
                        : DB::table($table)->delete());
                    $this->fail("{$operation} on {$table} succeeded.");
                } catch (QueryException $exception) {
                    $this->assertSame('45000', $exception->errorInfo[0], "{$operation} {$table}");
                }
            }
        }
    }

    public function test_document_numbers_require_a_transaction_and_follow_the_format(): void
    {
        $numbers = app(DocumentNumberService::class);

        DB::transaction(function () use ($numbers): void {
            $this->assertSame('RCT-2026-000001', $numbers->next('customer_receipt', '2026-12-05'));
            $this->assertSame('RCT-2026-000002', $numbers->next('customer_receipt', '2026-12-31'));
            $this->assertSame('RCT-2027-000001', $numbers->next('customer_receipt', '2027-01-01'));
        });

        DB::rollBack();
        try {
            $this->expectException(LogicException::class);
            $numbers->next('customer_receipt', '2026-12-05');
        } finally {
            DB::beginTransaction();
        }
    }
}
