<?php

namespace Tests\Feature\Sales;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesReturnPostingTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_sellable_return_restocks_credits_the_customer_and_keeps_books_balanced(): void
    {
        $this->standardTaxRate('VAT', '10.0000', '2026-01-01');
        $product = $this->product('150.0000', ['tax_category_id' => $this->taxCategoryId('STANDARD')]);
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '100', '90.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '10']]));

        $return = app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '4', 'stock_condition' => 'sellable']],
        ]);

        $this->assertSame(DocumentStatus::Posted, $return->status);
        $this->assertSame('600.00', (string) $return->net_total);
        $this->assertSame('60.00', (string) $return->tax_total);
        $this->assertSame('660.00', (string) $return->grand_total);
        $this->assertSame('94.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame('990.00', $this->ledgerBalance('1200'));
        $this->assertSame('540.00', $this->ledgerBalance('5010'));
        $this->assertSame('660.00', (string) $invoice->refresh()->amount_credited);
        $this->assertSame('990.00', (string) $invoice->balance_due);
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_damaged_return_credits_the_customer_without_restocking(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '50', '60.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '5']]));

        app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id,
            'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '2', 'stock_condition' => 'damaged']],
        ]);

        $this->assertSame('45.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame('300.00', $this->ledgerBalance('5010'));
        $this->assertAllJournalsBalanced();
    }

    public function test_return_without_invoice_credits_the_customer_and_restocks(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer();
        $this->receiveStock($product, $warehouse, '10', '60.00');
        $user = $this->superAdministrator();
        $this->actingAs($user);

        $return = app(SalesReturnService::class)->createWithoutInvoice($user, [
            'customer' => $customer->ulid,
            'warehouse_id' => $warehouse->ulid,
            'return_date' => '2026-12-10',
            'items' => [['product_id' => $product->ulid, 'unit_code' => DB::table('units_of_measure')->where('id', $product->base_unit_id)->value('code'), 'quantity' => '2', 'stock_condition' => 'sellable']],
        ]);

        $this->assertSame(DocumentStatus::Posted, $return->status);
        $this->assertNull($return->sales_invoice_id);
        $this->assertSame('200.00', (string) $return->grand_total);
        $this->assertSame('12.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertSame('-200.00', $this->ledgerBalance('1200'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_expired_and_damaged_returns_go_to_the_returns_and_damages_store(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $store = $this->damagedStore();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '50', '60.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '5']]));

        $linked = app(SalesReturnService::class)->createAndPost([
            'invoice_id' => $invoice->id, 'return_date' => '2026-12-10',
            'items' => [['line_number' => 1, 'quantity' => '2', 'stock_condition' => 'damaged']],
        ]);
        $unlinked = $this->returnWithoutInvoice($product, $warehouse, $customer, 'expired');

        $this->assertStock($product, $warehouse, '45.0000');
        $this->assertStock($product, $store, '3.0000');
        $this->assertSame((int) $store->id, (int) $linked->items()->value('return_warehouse_id'));
        $this->assertSame((int) $store->id, (int) $unlinked->items()->value('return_warehouse_id'));
        $this->assertSame('300.00', $this->ledgerBalance('5010'));
        $this->assertSame(0.0, (float) DB::table('inventory_valuations')->where('warehouse_id', $store->id)->value('total_value'));
        $this->assertTrue(app(InventoryReconciliationService::class)->reconcile()['ledger_matches_projections']);
        $this->assertAllJournalsBalanced();
    }

    public function test_command_moves_old_returns_into_the_store_once_and_only_with_apply(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse(['allow_negative_stock' => true]);
        $customer = $this->customer();
        // Posted before the branch had a store, with no product cost, as on the live system.
        $expired = $this->returnWithoutInvoice($product, $warehouse, $customer, 'expired');
        $wrong = $this->returnWithoutInvoice($product, $warehouse, $customer, 'sellable');
        $right = $this->returnWithoutInvoice($product, $warehouse, $customer, 'sellable');
        $this->assertStock($product, $warehouse, '2.0000');
        $store = $this->damagedStore();
        $journals = DB::table('journal_entries')->count();
        $options = ['--reclassify' => [$wrong->return_number]];

        $this->artisan('erp:returns-to-damaged-store', $options)->assertSuccessful();
        $this->assertStock($product, $store, '0.0000');

        $this->artisan('erp:returns-to-damaged-store', $options + ['--apply' => true])->assertSuccessful();
        $this->assertStock($product, $store, '2.0000');
        $this->assertStock($product, $warehouse, '1.0000');
        $this->assertSame('expired', $wrong->items()->value('stock_condition'));
        $this->assertSame('sellable', $right->items()->value('stock_condition'));
        $this->assertSame((int) $store->id, (int) $expired->items()->value('return_warehouse_id'));

        $this->artisan('erp:returns-to-damaged-store', ['--apply' => true])->expectsOutput('Nothing to move.')->assertSuccessful();
        $this->artisan('erp:returns-to-damaged-store', $options + ['--apply' => true])->assertFailed();
        $this->assertStock($product, $store, '2.0000');
        $this->assertSame($journals, DB::table('journal_entries')->count());
        $this->assertTrue(app(InventoryReconciliationService::class)->reconcile()['balanced']);
    }

    private function damagedStore(): Warehouse
    {
        return $this->warehouse(['name' => 'Returns & Damages', 'warehouse_type' => WarehouseType::Damaged, 'is_sellable_stock' => false]);
    }

    private function returnWithoutInvoice(Product $product, Warehouse $warehouse, Customer $customer, string $condition): SalesReturn
    {
        $user = $this->superAdministrator();
        $this->actingAs($user);

        return app(SalesReturnService::class)->createWithoutInvoice($user, [
            'customer' => $customer->ulid, 'warehouse_id' => $warehouse->ulid, 'return_date' => '2026-12-10',
            'items' => [['product_id' => $product->ulid, 'unit_code' => $product->baseUnit->code, 'quantity' => '1', 'stock_condition' => $condition]],
        ]);
    }

    private function assertStock(Product $product, Warehouse $warehouse, string $expected): void
    {
        $this->assertSame($expected, app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
    }

    public function test_cannot_return_more_than_was_invoiced(): void
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer()->forceFill(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 30]);
        $customer->save();
        $this->receiveStock($product, $warehouse, '50', '60.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '5']]));
        $service = app(SalesReturnService::class);
        $service->createAndPost(['invoice_id' => $invoice->id, 'return_date' => '2026-12-10', 'items' => [['line_number' => 1, 'quantity' => '3', 'stock_condition' => 'sellable']]]);

        $this->expectException(BusinessRuleException::class);
        $service->createAndPost(['invoice_id' => $invoice->id, 'return_date' => '2026-12-11', 'items' => [['line_number' => 1, 'quantity' => '3', 'stock_condition' => 'sellable']]]);
    }
}
