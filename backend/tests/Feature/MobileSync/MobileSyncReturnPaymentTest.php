<?php

namespace Tests\Feature\MobileSync;

use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * An invoice synced from the phone that also carries returned goods and, on a credit sale,
 * money taken now. Case ids (B1..B12) refer to Mobile/docs/INVOICE_RETURN_PAYMENT_TEST_PLAN.md.
 *
 * Every invoice sells 2 x LKR 120.00 = LKR 240.00 of product A; product B is returned at
 * LKR 100.00 a unit. No tax is configured on either product.
 */
class MobileSyncReturnPaymentTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private User $rep;

    private Product $sold;

    private Product $returned;

    private Warehouse $van;

    private int $representativeId;

    private string $deviceIdentifier = 'android-test-device-0002';

    private ?string $floatUlid = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();

        $this->rep = $this->userWithPermissions(['mobile.sync', 'sales.invoices.create', 'sales.returns.create', 'collections.receipts.create']);
        $this->representativeId = DB::table('sales_representatives')->insertGetId([
            'ulid' => (string) Str::ulid(), 'branch_id' => $this->branch->id, 'user_id' => $this->rep->id,
            'code' => 'REP02', 'name' => 'Route rep', 'cash_holding_limit' => '0', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->sold = $this->product('120.0000');
        $this->returned = $this->product('100.0000');
        $this->van = $this->warehouse(['warehouse_type' => WarehouseType::Representative, 'sales_representative_id' => $this->representativeId]);
        $this->receiveStock($this->sold, $this->van, '50', '70');

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/v1/mobile/devices', ['device_identifier' => $this->deviceIdentifier, 'platform' => 'android'])->assertCreated();
        Sanctum::actingAs($this->userWithPermissions(['mobile.devices.manage']));
        $deviceUlid = DB::table('mobile_devices')->where('device_identifier', $this->deviceIdentifier)->value('ulid');
        $this->postJson("/api/v1/mobile/devices/{$deviceUlid}/approve", ['sales_representative_id' => $this->representativeId])->assertOk();
        Sanctum::actingAs($this->rep);
    }

    public function test_b1_cash_sale_with_a_sellable_return_collects_the_difference_and_restocks(): void
    {
        $customer = $this->routeCustomer();
        $clientId = (string) Str::ulid();

        $this->sync([$this->item($clientId, $customer, 'cash', returns: [$this->returnLine('1', 'sellable')])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = $this->invoice($clientId);
        $this->assertSame('240.00', $invoice->grand_total);
        $this->assertSame('100.00', $invoice->amount_credited);
        $this->assertSame('140.00', $invoice->amount_paid);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame('paid', $invoice->payment_status);

        $return = DB::table('sales_returns')->where('client_reference', $clientId)->first();
        $this->assertSame((int) $invoice->id, (int) $return->sales_invoice_id);
        $this->assertSame('posted', $return->status);
        $this->assertSame('100.00', $return->grand_total);

        $this->assertSame('140.00', DB::table('customer_receipts')->where('cash_sale_invoice_id', $invoice->id)->value('total_amount'));
        $this->assertStock($this->sold, '48.0000');
        $this->assertStock($this->returned, '1.0000');
        $this->assertSame('0.00', $this->customerBalance($customer));
        $this->assertBooksBalance();
    }

    public function test_b2_a_damaged_return_credits_the_customer_but_is_not_restocked(): void
    {
        $customer = $this->routeCustomer();
        $clientId = (string) Str::ulid();

        $this->sync([$this->item($clientId, $customer, 'cash', returns: [$this->returnLine('1', 'damaged')])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = $this->invoice($clientId);
        $this->assertSame('100.00', $invoice->amount_credited);
        $this->assertSame('140.00', $invoice->amount_paid);
        $this->assertStock($this->returned, '0.0000');
        $this->assertBooksBalance();
    }

    public function test_b3_cash_sale_with_a_return_worth_more_than_the_invoice_leaves_the_excess_as_credit(): void
    {
        $customer = $this->routeCustomer();
        $clientId = (string) Str::ulid();

        $this->sync([$this->item($clientId, $customer, 'cash', returns: [$this->returnLine('3', 'sellable')])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = $this->invoice($clientId);
        $this->assertSame('240.00', $invoice->amount_credited);
        $this->assertSame('0.00', $invoice->amount_paid);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertSame(0, DB::table('customer_receipts')->count(), 'No cash is collected when the return covers the sale.');
        $this->assertSame('-60.00', $this->customerBalance($customer));
        $this->assertBooksBalance();
    }

    public function test_b4_credit_sale_deducts_the_return_before_the_part_payment(): void
    {
        $customer = $this->creditCustomer();
        $clientId = (string) Str::ulid();

        $this->sync([$this->item($clientId, $customer, 'credit', returns: [$this->returnLine('1')], payments: [$this->cash('50.00')])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = $this->invoice($clientId);
        $this->assertSame('100.00', $invoice->amount_credited);
        $this->assertSame('50.00', $invoice->amount_paid);
        $this->assertSame('90.00', $invoice->balance_due);
        $this->assertSame('partial', $invoice->payment_status);
        $this->assertSame('0.00', DB::table('customer_receipts')->where('client_reference', $clientId)->value('unallocated_amount'));
        $this->assertSame('90.00', $this->customerBalance($customer));
        $this->assertBooksBalance();
    }

    public function test_b5_paying_more_than_a_credit_sale_settles_it_and_keeps_the_excess_as_customer_credit(): void
    {
        $customer = $this->creditCustomer();
        $clientId = (string) Str::ulid();

        $this->sync([$this->item($clientId, $customer, 'credit', payments: [$this->cash('200.00'), $this->cash('100.00')])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = $this->invoice($clientId);
        $this->assertSame('240.00', $invoice->amount_paid);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame('paid', $invoice->payment_status);
        $receipt = DB::table('customer_receipts')->where('client_reference', $clientId)->first();
        $this->assertSame('300.00', $receipt->total_amount);
        $this->assertSame('60.00', $receipt->unallocated_amount);
        $this->assertSame('-60.00', $this->customerBalance($customer));
        $this->assertBooksBalance();
    }

    public function test_b6_full_payment_then_a_return_keeps_the_return_value_as_customer_credit(): void
    {
        $customer = $this->creditCustomer();
        $clientId = (string) Str::ulid();

        $this->sync([$this->item($clientId, $customer, 'credit', returns: [$this->returnLine('1')], payments: [$this->cash('240.00')])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = $this->invoice($clientId);
        $this->assertSame('100.00', $invoice->amount_credited);
        $this->assertSame('140.00', $invoice->amount_paid);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertSame('100.00', DB::table('customer_receipts')->where('client_reference', $clientId)->value('unallocated_amount'));
        $this->assertSame('-100.00', $this->customerBalance($customer));
        $this->assertBooksBalance();
    }

    public function test_b7_a_payment_on_a_cash_sale_is_refused_and_nothing_posts(): void
    {
        $this->sync([$this->item((string) Str::ulid(), $this->routeCustomer(), 'cash', payments: [$this->cash('50.00')])])
            ->assertJsonPath('data.results.0.error_code', 'PAYMENT_ON_CASH_SALE');

        $this->assertNothingPosted();
    }

    public function test_b8_a_return_needs_the_return_permission(): void
    {
        $permissionId = DB::table('permissions')->where('code', 'sales.returns.create')->value('id');
        DB::table('permission_role')->where('permission_id', $permissionId)->delete();
        app(PermissionResolver::class)->flush();

        $this->sync([$this->item((string) Str::ulid(), $this->routeCustomer(), 'cash', returns: [$this->returnLine('1')])])
            ->assertJsonPath('data.results.0.error_code', 'RETURN_NOT_ALLOWED');

        $this->assertNothingPosted();
    }

    public function test_b9_a_failing_return_rolls_back_the_invoice_and_the_payment(): void
    {
        $line = $this->returnLine('1') + ['unit_price' => '150.0000'];

        $this->sync([$this->item((string) Str::ulid(), $this->creditCustomer(), 'credit', returns: [$line], payments: [$this->cash('100.00')])])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'PRICE_OVERRIDE_NOT_ALLOWED');

        $this->assertNothingPosted();
        $this->assertStock($this->sold, '50.0000');
    }

    public function test_b10_retrying_the_same_transaction_posts_nothing_new(): void
    {
        $clientId = (string) Str::ulid();
        $item = $this->item($clientId, $this->creditCustomer(), 'credit', returns: [$this->returnLine('1')], payments: [$this->cash('300.00')]);

        $this->sync([$item])->assertJsonPath('data.results.0.status', 'processed');
        $this->sync([$item])->assertJsonPath('data.results.0.status', 'duplicate');

        $this->assertSame(1, DB::table('sales_invoices')->count());
        $this->assertSame(1, DB::table('sales_returns')->count());
        $this->assertSame(1, DB::table('customer_receipts')->count());
        $this->assertStock($this->sold, '48.0000');
        $this->assertBooksBalance();
    }

    public function test_b11_an_unknown_stock_condition_is_rejected(): void
    {
        $this->sync([$this->item((string) Str::ulid(), $this->routeCustomer(), 'cash', returns: [$this->returnLine('1', 'broken')])])
            ->assertJsonPath('data.results.0.status', 'rejected');

        $this->assertNothingPosted();
    }

    /**
     * @param  list<array<string, string>>  $returns
     * @param  list<array<string, string>>  $payments
     * @return array<string, mixed>
     */
    private function item(string $clientId, Customer $customer, string $saleType, array $returns = [], array $payments = []): array
    {
        return [
            'client_transaction_id' => $clientId,
            'type' => 'sales_invoice',
            'client_created_at' => '2026-12-05T08:15:00+05:30',
            'payload' => array_filter([
                'customer_id' => $customer->ulid,
                'warehouse_id' => $this->van->ulid,
                'sale_type' => $saleType,
                'invoice_date' => '2026-12-05',
                'items' => [['product_id' => $this->sold->ulid, 'unit_code' => 'PKT', 'quantity' => '2']],
                'returns' => $returns,
                'payments' => $payments,
            ], fn (mixed $value): bool => $value !== []),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function returnLine(string $quantity, string $condition = 'sellable'): array
    {
        return ['product_id' => $this->returned->ulid, 'unit_code' => 'PKT', 'quantity' => $quantity, 'stock_condition' => $condition];
    }

    /**
     * @return array<string, string>
     */
    private function cash(string $amount): array
    {
        // The fixture creates the representative's float on every call, so look it up once.
        $this->floatUlid ??= DB::table('cash_bank_accounts')->where('id', $this->representativeCashAccountId($this->representativeId))->value('ulid');

        return ['payment_method_code' => 'CASH', 'cash_bank_account_id' => $this->floatUlid, 'amount' => $amount];
    }

    private function routeCustomer(): Customer
    {
        return $this->customer(['default_sales_representative_id' => $this->representativeId]);
    }

    private function creditCustomer(): Customer
    {
        return $this->customer([
            'default_sales_representative_id' => $this->representativeId,
            'is_credit_allowed' => true, 'credit_limit' => '10000', 'credit_days' => 14,
        ]);
    }

    private function invoice(string $clientId): object
    {
        return DB::table('sales_invoices')->where('client_reference', $clientId)->first();
    }

    private function customerBalance(Customer $customer): string
    {
        return number_format((float) DB::table('customer_ledger_entries')->where('customer_id', $customer->id)->sum(DB::raw('debit - credit')), 2, '.', '');
    }

    private function assertStock(Product $product, string $expected): void
    {
        $this->assertSame($expected, app(InventoryLedgerService::class)->availableQuantity((int) $product->id, (int) $this->van->id));
    }

    private function assertNothingPosted(): void
    {
        $this->assertSame(0, DB::table('sales_invoices')->count());
        $this->assertSame(0, DB::table('sales_returns')->count());
        $this->assertSame(0, DB::table('customer_receipts')->count());
        $this->assertSame(0, DB::table('customer_ledger_entries')->count());
    }

    /**
     * B12: every case leaves the books in balance.
     */
    private function assertBooksBalance(): void
    {
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    private function sync(array $items): TestResponse
    {
        return $this->postJson('/api/v1/mobile/sync', ['batch_id' => (string) Str::ulid(), 'items' => $items], ['X-Device-Id' => $this->deviceIdentifier]);
    }
}
