<?php

namespace Tests\Feature\MobileSync;

use App\Modules\AccessControl\Models\Permission;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\FreeIssueScheme;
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

class MobileSyncTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private User $rep;

    private Product $productA;

    private Warehouse $repStore;

    private int $representativeId;

    private string $deviceIdentifier = 'android-test-device-0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();

        $this->rep = $this->userWithPermissions(['mobile.sync', 'sales.invoices.create', 'collections.receipts.create', 'expenses.create']);
        $this->representativeId = $representativeId = DB::table('sales_representatives')->insertGetId([
            'ulid' => (string) Str::ulid(), 'branch_id' => $this->branch->id, 'user_id' => $this->rep->id,
            'code' => 'REP01', 'name' => 'Route rep', 'cash_holding_limit' => '0', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->productA = $this->product('120.0000');
        $this->repStore = $this->warehouse(['warehouse_type' => WarehouseType::Representative, 'sales_representative_id' => $representativeId]);
        $this->receiveStock($this->productA, $this->repStore, '50', '70');

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/v1/mobile/devices', ['device_identifier' => $this->deviceIdentifier, 'platform' => 'android'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $admin = $this->userWithPermissions(['mobile.devices.manage']);
        Sanctum::actingAs($admin);
        $deviceUlid = DB::table('mobile_devices')->where('device_identifier', $this->deviceIdentifier)->value('ulid');
        $this->postJson("/api/v1/mobile/devices/{$deviceUlid}/approve", ['sales_representative_id' => $representativeId])->assertOk();

        Sanctum::actingAs($this->rep);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceItem(string $clientId, string $quantity = '2', array $extra = []): array
    {
        return [
            'client_transaction_id' => $clientId,
            'type' => 'sales_invoice',
            'client_created_at' => '2026-12-05T08:15:00+05:30',
            'payload' => [
                'customer_id' => $this->customer(['default_sales_representative_id' => $this->representativeId])->ulid,
                'warehouse_id' => $this->repStore->ulid,
                'sale_type' => 'cash',
                'invoice_date' => '2026-12-05',
                'items' => [['product_id' => $this->productA->ulid, 'unit_code' => 'PKT', 'quantity' => $quantity] + $extra],
            ],
        ];
    }

    private function sync(array $items, ?string $batchId = null, ?string $device = null): TestResponse
    {
        return $this->postJson('/api/v1/mobile/sync', ['batch_id' => $batchId ?? (string) Str::ulid(), 'items' => $items], ['X-Device-Id' => $device ?? $this->deviceIdentifier]);
    }

    public function test_offline_invoice_is_posted_once_with_server_side_pricing(): void
    {
        $clientId = (string) Str::ulid();
        $item = $this->invoiceItem($clientId, '2', ['unit_price' => '1.00']);

        $response = $this->sync([$item])->assertOk();

        $response->assertJsonPath('data.results.0.status', 'processed');
        $invoice = DB::table('sales_invoices')->where('client_reference', $clientId)->first();
        $this->assertSame('posted', $invoice->status);
        $this->assertSame('mobile', $invoice->origin);
        $this->assertSame('240.00', $invoice->grand_total, 'Server must ignore client prices.');
        $this->assertSame('48.0000', app(InventoryLedgerService::class)->availableQuantity($this->productA->id, $this->repStore->id));
    }

    public function test_retrying_the_same_transaction_returns_duplicate_and_posts_nothing_new(): void
    {
        $item = $this->invoiceItem((string) Str::ulid());
        $batch = (string) Str::ulid();

        $this->sync([$item], $batch)->assertJsonPath('data.results.0.status', 'processed');
        $this->sync([$item], $batch)->assertJsonPath('data.results.0.status', 'duplicate');
        $this->sync([$item])->assertJsonPath('data.results.0.status', 'duplicate');

        $this->assertSame(1, DB::table('sales_invoices')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'sales_invoice')->count());
        $this->assertSame('48.0000', app(InventoryLedgerService::class)->availableQuantity($this->productA->id, $this->repStore->id));
    }

    public function test_reusing_a_client_id_for_different_data_is_rejected(): void
    {
        $clientId = (string) Str::ulid();
        $this->sync([$this->invoiceItem($clientId, '1')])->assertJsonPath('data.results.0.status', 'processed');

        $this->sync([$this->invoiceItem($clientId, '5')])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'CLIENT_ID_CONFLICT');
    }

    public function test_one_bad_item_does_not_block_the_rest_of_the_batch(): void
    {
        $good = $this->invoiceItem((string) Str::ulid(), '3');
        $tooMuch = $this->invoiceItem((string) Str::ulid(), '500');
        $invalid = ['client_transaction_id' => (string) Str::ulid(), 'type' => 'sales_invoice', 'payload' => ['sale_type' => 'barter']];

        $response = $this->sync([$tooMuch, $good, $invalid])->assertOk();

        $response->assertJsonPath('data.status', 'partially_failed')
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('data.results.1.status', 'processed')
            ->assertJsonPath('data.results.2.error_code', 'VALIDATION_FAILED');

        $this->assertSame(2, DB::table('sync_errors')->count());
        $this->assertSame(1, DB::table('sales_invoices')->count(), 'The rejected invoice must leave no partial document.');
    }

    public function test_unapproved_device_and_other_users_cannot_sync(): void
    {
        $this->postJson('/api/v1/mobile/devices', ['device_identifier' => 'unapproved-device', 'platform' => 'android'])->assertCreated();
        $this->sync([$this->invoiceItem((string) Str::ulid())], device: 'unapproved-device')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'DEVICE_NOT_ACTIVE');

        Sanctum::actingAs($this->userWithPermissions(['mobile.sync']));
        $this->sync([$this->invoiceItem((string) Str::ulid())])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'DEVICE_NOT_ASSIGNED_TO_USER');

        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    public function test_device_list_shows_pending_first_and_approval_accepts_representative_ulid(): void
    {
        $this->postJson('/api/v1/mobile/devices', ['device_identifier' => 'second-device', 'platform' => 'android', 'model' => 'Pixel 7'])->assertCreated();
        $this->getJson('/api/v1/mobile/devices')->assertForbidden();

        Sanctum::actingAs($this->userWithPermissions(['mobile.devices.manage']));
        $this->getJson('/api/v1/mobile/devices')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.model', 'Pixel 7')
            ->assertJsonPath('data.0.sales_representative', null)
            ->assertJsonPath('data.1.status', 'active')
            ->assertJsonPath('data.1.sales_representative.code', 'REP01');

        $pendingUlid = DB::table('mobile_devices')->where('device_identifier', 'second-device')->value('ulid');
        $representativeUlid = DB::table('sales_representatives')->where('code', 'REP01')->value('ulid');

        $this->postJson("/api/v1/mobile/devices/{$pendingUlid}/approve", ['sales_representative_id' => (string) Str::ulid()])
            ->assertUnprocessable();
        $this->postJson("/api/v1/mobile/devices/{$pendingUlid}/approve", ['sales_representative_id' => $representativeUlid])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->getJson('/api/v1/mobile/devices?status=pending')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_gps_points_are_ingested_idempotently(): void
    {
        $points = [
            ['client_point_id' => (string) Str::ulid(), 'latitude' => 6.7, 'longitude' => 81.1, 'recorded_at' => '2026-12-05T03:00:00Z'],
            ['client_point_id' => (string) Str::ulid(), 'latitude' => 6.71, 'longitude' => 81.11, 'recorded_at' => '2026-12-05T03:01:00Z'],
        ];
        $item = ['client_transaction_id' => (string) Str::ulid(), 'type' => 'gps_points', 'payload' => ['points' => $points]];

        $this->sync([$item])->assertJsonPath('data.results.0.status', 'processed');
        $this->sync([['client_transaction_id' => (string) Str::ulid()] + $item])->assertJsonPath('data.results.0.status', 'processed');

        $this->assertSame(2, DB::table('gps_locations')->count());
    }

    public function test_a_duplicate_acknowledgement_returns_the_original_server_id(): void
    {
        $item = $this->invoiceItem((string) Str::ulid());

        $first = $this->sync([$item])->assertJsonPath('data.results.0.status', 'processed');
        $serverId = $first->json('data.results.0.server_id');
        $this->assertNotNull($serverId);

        $this->sync([$item])
            ->assertJsonPath('data.results.0.status', 'duplicate')
            ->assertJsonPath('data.results.0.server_id', $serverId);
    }

    public function test_an_invoice_for_a_customer_of_another_representative_is_rejected(): void
    {
        $item = $this->invoiceItem((string) Str::ulid());
        $item['payload']['customer_id'] = $this->customer()->ulid;

        $this->sync([$item])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'CUSTOMER_NOT_ASSIGNED');

        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    public function test_a_receipt_for_a_customer_of_another_representative_is_rejected(): void
    {
        $item = [
            'client_transaction_id' => (string) Str::ulid(),
            'type' => 'customer_receipt',
            'payload' => [
                'customer_id' => $this->customer()->ulid,
                'receipt_date' => '2026-12-05',
                'payments' => [[
                    'payment_method_code' => 'CASH',
                    'cash_bank_account_id' => DB::table('cash_bank_accounts')->where('id', $this->cashAccountId())->value('ulid'),
                    'amount' => '100.00',
                ]],
            ],
        ];

        $this->sync([$item])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'CUSTOMER_NOT_ASSIGNED');

        $this->assertSame(0, DB::table('customer_receipts')->count());
    }

    public function test_a_collection_sent_without_invoices_settles_the_oldest_debt(): void
    {
        $customer = $this->customer([
            'default_sales_representative_id' => $this->representativeId,
            'is_credit_allowed' => true, 'credit_limit' => '10000', 'credit_days' => 14,
        ]);
        $invoiceId = (string) Str::ulid();
        $invoice = $this->invoiceItem($invoiceId);
        $invoice['payload']['customer_id'] = $customer->ulid;
        $invoice['payload']['sale_type'] = 'credit';
        $receiptId = (string) Str::ulid();
        $float = DB::table('cash_bank_accounts')->where('id', $this->representativeCashAccountId($this->representativeId))->value('ulid');

        $this->sync([$invoice, [
            'client_transaction_id' => $receiptId,
            'type' => 'customer_receipt',
            'payload' => [
                'customer_id' => $customer->ulid,
                'receipt_date' => '2026-12-05',
                'payments' => [['payment_method_code' => 'CASH', 'cash_bank_account_id' => $float, 'amount' => '300.00']],
                'allocations' => [],
            ],
        ]])->assertJsonPath('data.results.1.status', 'processed');

        $this->assertSame('0.00', DB::table('sales_invoices')->where('client_reference', $invoiceId)->value('balance_due'));
        $this->assertSame('60.00', DB::table('customer_receipts')->where('client_reference', $receiptId)->value('unallocated_amount'));

        // A receipt left open by the old server is picked up by the command, only with --apply.
        DB::table('customer_receipt_allocations')->delete();
        DB::table('sales_invoices')->update(['amount_paid' => '0', 'balance_due' => '240.00', 'payment_status' => 'unpaid']);
        DB::table('customer_receipts')->update(['allocated_amount' => '0', 'unallocated_amount' => '300.00']);

        $this->artisan('erp:allocate-mobile-receipts')->assertSuccessful();
        $this->assertSame('300.00', DB::table('customer_receipts')->value('unallocated_amount'));

        $this->artisan('erp:allocate-mobile-receipts', ['--apply' => true])->assertSuccessful();
        $this->assertSame('60.00', DB::table('customer_receipts')->value('unallocated_amount'));
        $this->assertSame('0.00', DB::table('sales_invoices')->value('balance_due'));
    }

    public function test_a_collection_claiming_an_already_paid_opening_balance_is_capped_not_rejected(): void
    {
        $customer = $this->customer(['default_sales_representative_id' => $this->representativeId]);
        app(CustomerOpeningBalanceService::class)->post($customer, '100.00', '2026-12-01');
        $float = DB::table('cash_bank_accounts')->where('id', $this->representativeCashAccountId($this->representativeId))->value('ulid');
        $collection = fn (): array => [
            'client_transaction_id' => (string) Str::ulid(),
            'type' => 'customer_receipt',
            'payload' => [
                'customer_id' => $customer->ulid,
                'receipt_date' => '2026-12-05',
                'payments' => [['payment_method_code' => 'CASH', 'cash_bank_account_id' => $float, 'amount' => '70.00']],
                'opening_balance_amount' => '70.00',
                'allocations' => [],
            ],
        ];

        $this->sync([$collection(), $collection()])
            ->assertJsonPath('data.results.0.status', 'processed')
            ->assertJsonPath('data.results.1.status', 'processed');

        $receipts = DB::table('customer_receipts')->orderBy('id')->get();
        $this->assertSame(['70.00', '30.00'], $receipts->pluck('opening_allocated_amount')->all());
        $this->assertSame(['0.00', '40.00'], $receipts->pluck('unallocated_amount')->all());
    }

    public function test_a_collection_for_an_invoice_already_paid_is_capped_not_rejected(): void
    {
        $customer = $this->customer([
            'default_sales_representative_id' => $this->representativeId,
            'is_credit_allowed' => true, 'credit_limit' => '10000', 'credit_days' => 14,
        ]);
        $invoiceId = (string) Str::ulid();
        $invoice = $this->invoiceItem($invoiceId);
        $invoice['payload']['customer_id'] = $customer->ulid;
        $invoice['payload']['sale_type'] = 'credit';
        $float = DB::table('cash_bank_accounts')->where('id', $this->representativeCashAccountId($this->representativeId))->value('ulid');
        $collection = fn (): array => [
            'client_transaction_id' => (string) Str::ulid(),
            'type' => 'customer_receipt',
            'payload' => [
                'customer_id' => $customer->ulid,
                'receipt_date' => '2026-12-05',
                'payments' => [['payment_method_code' => 'CASH', 'cash_bank_account_id' => $float, 'amount' => '200.00']],
                'allocations' => [['invoice' => $invoiceId, 'amount' => '200.00']],
            ],
        ];

        $this->sync([$invoice, $collection(), $collection(), $collection()])
            ->assertJsonPath('data.results.1.status', 'processed')
            ->assertJsonPath('data.results.2.status', 'processed')
            ->assertJsonPath('data.results.3.status', 'processed');

        $receipts = DB::table('customer_receipts')->orderBy('id')->get();
        $this->assertSame(['200.00', '40.00', '0.00'], $receipts->pluck('allocated_amount')->all());
        $this->assertSame(['0.00', '160.00', '200.00'], $receipts->pluck('unallocated_amount')->all());
        $this->assertSame('0.00', DB::table('sales_invoices')->value('balance_due'));
    }

    public function test_a_representative_with_price_override_can_set_the_price(): void
    {
        $this->grantRepresentative('sales.prices.override');
        $clientId = (string) Str::ulid();

        $this->sync([$this->invoiceItem($clientId, '2', ['unit_price' => '110.00'])])
            ->assertJsonPath('data.results.0.status', 'processed');

        $invoice = DB::table('sales_invoices')->where('client_reference', $clientId)->first();
        $this->assertSame('220.00', $invoice->grand_total);
        $this->assertSame('110.0000', DB::table('sales_invoice_items')->where('sales_invoice_id', $invoice->id)->value('unit_price'));
    }

    public function test_an_overridden_price_below_the_minimum_is_rejected(): void
    {
        $this->grantRepresentative('sales.prices.override');
        DB::table('product_prices')->where('product_id', $this->productA->id)->update(['minimum_price' => '100.0000']);

        $this->sync([$this->invoiceItem((string) Str::ulid(), '2', ['unit_price' => '90.00'])])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'PRICE_BELOW_MINIMUM');

        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    private function grantRepresentative(string $permission): void
    {
        $role = Role::query()->create(['code' => 'test_'.Str::lower(Str::random(8)), 'name' => 'Extra', 'is_system' => false]);
        $role->permissions()->sync(Permission::query()->where('code', $permission)->pluck('id'));
        $this->rep->roles()->attach($role->id);
        app(PermissionResolver::class)->flush();
    }

    public function test_free_issue_lines_need_the_free_issue_permission(): void
    {
        $this->sync([$this->invoiceItem((string) Str::ulid(), '2', ['is_free_issue' => true])])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'FREE_ISSUE_NOT_ALLOWED');

        $this->assertSame(0, DB::table('sales_invoices')->count());
        $this->assertSame('50.0000', app(InventoryLedgerService::class)->availableQuantity($this->productA->id, $this->repStore->id));
    }

    public function test_a_printed_scheme_free_line_is_accepted_only_when_earned(): void
    {
        FreeIssueScheme::query()->create([
            'code' => 'FI-SYNC', 'name' => 'Buy 10 get 1', 'product_id' => $this->productA->id, 'free_product_id' => $this->productA->id,
            'buy_base_quantity' => '10', 'free_base_quantity' => '1', 'valid_from' => '2026-01-01',
            // Replaced on the server after the phone printed this sale.
            'valid_to' => '2026-12-01', 'is_active' => false,
        ]);
        $withFree = function (string $paid, string $free): array {
            $item = $this->invoiceItem((string) Str::ulid(), $paid);
            $item['payload']['items'][] = [
                'product_id' => $this->productA->ulid, 'unit_code' => 'PKT', 'quantity' => $free,
                'is_free_issue' => true, 'free_issue_scheme_code' => 'FI-SYNC',
            ];

            return $item;
        };

        $this->sync([$withFree('9', '1')])->assertJsonPath('data.results.0.error_code', 'FREE_ISSUE_NOT_EARNED');
        $this->sync([$withFree('10', '2')])->assertJsonPath('data.results.0.error_code', 'FREE_ISSUE_NOT_EARNED');
        $this->sync([$withFree('10', '1')])->assertJsonPath('data.results.0.status', 'processed');

        $this->assertSame('39.0000', app(InventoryLedgerService::class)->availableQuantity($this->productA->id, $this->repStore->id));
        $this->assertSame('1200.00', DB::table('sales_invoices')->value('grand_total'));
    }

    public function test_each_transaction_type_needs_its_own_permission(): void
    {
        $limitedUser = $this->userWithPermissions(['mobile.sync']);
        $limitedRepresentativeId = DB::table('sales_representatives')->insertGetId([
            'ulid' => (string) Str::ulid(), 'branch_id' => $this->branch->id, 'user_id' => $limitedUser->id,
            'code' => 'REP02', 'name' => 'Limited rep', 'cash_holding_limit' => '0', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $deviceId = DB::table('mobile_devices')->where('device_identifier', $this->deviceIdentifier)->value('id');
        DB::table('device_assignments')->where('mobile_device_id', $deviceId)->update(['assigned_to' => now()]);
        DB::table('device_assignments')->insert([
            'mobile_device_id' => $deviceId, 'sales_representative_id' => $limitedRepresentativeId,
            'assigned_from' => now()->subSecond(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs($limitedUser);

        $item = $this->invoiceItem((string) Str::ulid());
        $item['payload']['customer_id'] = $this->customer(['default_sales_representative_id' => $limitedRepresentativeId])->ulid;

        $this->sync([$item])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'FORBIDDEN');

        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    public function test_a_device_without_a_representative_cannot_sync(): void
    {
        $deviceId = DB::table('mobile_devices')->where('device_identifier', $this->deviceIdentifier)->value('id');
        DB::table('device_assignments')->where('mobile_device_id', $deviceId)->update(['assigned_to' => now()]);

        $this->sync([$this->invoiceItem((string) Str::ulid())])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'DEVICE_NOT_ASSIGNED');

        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    public function test_a_device_cannot_be_approved_without_a_representative(): void
    {
        $this->postJson('/api/v1/mobile/devices', ['device_identifier' => 'unassigned-device', 'platform' => 'android'])->assertCreated();
        Sanctum::actingAs($this->userWithPermissions(['mobile.devices.manage']));
        $deviceUlid = DB::table('mobile_devices')->where('device_identifier', 'unassigned-device')->value('ulid');

        $this->postJson("/api/v1/mobile/devices/{$deviceUlid}/approve", [])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->assertSame('pending', DB::table('mobile_devices')->where('ulid', $deviceUlid)->value('status'));
    }

    public function test_snapshot_gives_the_representative_everything_needed_to_bill_offline(): void
    {
        $customer = $this->customer(['default_sales_representative_id' => $this->representativeId]);
        $this->customer();

        $response = $this->getJson('/api/v1/mobile/snapshot', ['X-Device-Id' => $this->deviceIdentifier])->assertOk();

        $response->assertJsonPath('data.customers.0.id', $customer->ulid)
            ->assertJsonCount(1, 'data.customers')
            ->assertJsonPath('data.warehouses.0.id', $this->repStore->ulid)
            ->assertJsonPath('data.stock.0.product_id', $this->productA->ulid);
        $this->assertContains($this->productA->ulid, array_column($response->json('data.products'), 'id'));
        $this->assertArrayHasKey($customer->ulid, $response->json('data.customer_balances'));
        $this->assertNotEmpty($response->json('data.prices'));
    }

    public function test_snapshot_lists_the_branches_and_routes_of_the_customer_form(): void
    {
        $response = $this->getJson('/api/v1/mobile/snapshot', ['X-Device-Id' => $this->deviceIdentifier])->assertOk();

        $this->assertContains($this->branch->ulid, array_column($response->json('data.branches'), 'id'));
        $this->assertIsArray($response->json('data.sales_routes'));
    }

    /**
     * @return array<string, mixed>
     */
    private function customerItem(array $payload = []): array
    {
        return [
            'client_transaction_id' => (string) Str::ulid(),
            'type' => 'customer',
            'payload' => $payload + ['id' => (string) Str::ulid(), 'name' => 'Offline Shop', 'branch_id' => $this->branch->ulid],
        ];
    }

    public function test_a_customer_added_offline_is_created_once_and_can_be_billed_in_the_same_batch(): void
    {
        foreach (['master_data.customers.create', 'master_data.customers.manage_credit', 'master_data.customers.manage_opening_balance'] as $permission) {
            $this->grantRepresentative($permission);
        }
        $customer = $this->customerItem([
            'phone' => '0771234567',
            'addresses' => [['address_type' => 'billing', 'line1' => '12 Main St', 'city' => 'Wellawaya', 'is_default' => true]],
            'credit' => ['credit_limit' => '5000', 'credit_days' => 30],
            'opening_balance' => ['amount' => '670.00', 'date' => '2026-12-01'],
        ]);
        $invoice = $this->invoiceItem((string) Str::ulid());
        $invoice['payload']['customer_id'] = $customer['payload']['id'];
        $invoice['payload']['sale_type'] = 'credit';

        $this->sync([$customer, $invoice])
            ->assertJsonPath('data.results.0.status', 'processed')
            ->assertJsonPath('data.results.0.server_id', $customer['payload']['id'])
            ->assertJsonPath('data.results.1.status', 'processed');
        $this->sync([$customer])->assertJsonPath('data.results.0.status', 'duplicate');

        $row = DB::table('customers')->where('ulid', $customer['payload']['id'])->sole();
        $this->assertSame('Offline Shop', $row->name);
        $this->assertNotEmpty($row->code);
        $this->assertSame($this->representativeId, (int) $row->default_sales_representative_id);
        $this->assertSame('5000.00', $row->credit_limit);
        $this->assertSame(1, DB::table('customer_addresses')->where('customer_id', $row->id)->count());
        $this->assertSame((int) $row->id, (int) DB::table('sales_invoices')->value('customer_id'));
        $this->assertSame('910.00', (string) DB::table('customer_ledger_entries')->where('customer_id', $row->id)->selectRaw('SUM(debit - credit) AS b')->value('b'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_a_refused_customer_can_be_corrected_with_the_same_id(): void
    {
        $this->grantRepresentative('master_data.customers.create');
        $wrong = $this->customerItem(['email' => 'not-an-email']);
        $this->sync([$wrong])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'VALIDATION_FAILED');

        $this->sync([$this->customerItem(['id' => $wrong['payload']['id']])])->assertJsonPath('data.results.0.status', 'processed');
        $this->sync([$this->customerItem(['id' => $wrong['payload']['id']])])->assertJsonPath('data.results.0.status', 'rejected');

        $this->assertSame(1, DB::table('customers')->where('ulid', $wrong['payload']['id'])->count());
    }

    public function test_an_offline_customer_needs_the_permission_for_each_part(): void
    {
        $this->sync([$this->customerItem()])->assertJsonPath('data.results.0.error_code', 'FORBIDDEN');

        $this->grantRepresentative('master_data.customers.create');
        $this->sync([$this->customerItem(['credit' => ['credit_limit' => '5000', 'credit_days' => 30]])])
            ->assertJsonPath('data.results.0.error_code', 'FORBIDDEN');
        $this->sync([$this->customerItem(['opening_balance' => ['amount' => '10.00', 'date' => '2026-12-01']])])
            ->assertJsonPath('data.results.0.error_code', 'FORBIDDEN');

        $this->assertSame(0, DB::table('customers')->where('name', 'Offline Shop')->count(), 'A refused customer must leave nothing behind.');
    }

    public function test_snapshot_needs_an_approved_device(): void
    {
        $this->getJson('/api/v1/mobile/snapshot', ['X-Device-Id' => 'unknown-device'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'DEVICE_NOT_ACTIVE');
    }

    public function test_representative_reserves_numbers_and_an_offline_invoice_keeps_its_number(): void
    {
        $block = $this->postJson('/api/v1/mobile/invoice-number-blocks', ['remaining' => 0], ['X-Device-Id' => $this->deviceIdentifier])
            ->assertCreated()
            ->assertJsonPath('data.prefix', 'INV-REP01')
            ->assertJsonPath('data.start_number', 1)
            ->assertJsonPath('data.end_number', 100)
            ->json('data');

        $number = sprintf('INV-REP01-%d-%06d', $block['year'], 7);
        $item = $this->invoiceItem((string) Str::ulid());
        $item['payload']['invoice_number'] = $number;

        $this->sync([$item])->assertJsonPath('data.results.0.status', 'processed')->assertJsonPath('data.results.0.server_reference', $number);
        $this->assertSame($number, DB::table('sales_invoices')->value('invoice_number'));

        // A later request receives the next range, never the same numbers.
        $second = $this->postJson('/api/v1/mobile/invoice-number-blocks', ['remaining' => 0], ['X-Device-Id' => $this->deviceIdentifier])->assertCreated();
        $this->assertSame(101, $second->json('data.start_number'));
    }

    public function test_a_phone_with_plenty_of_numbers_is_not_given_more(): void
    {
        $this->postJson('/api/v1/mobile/invoice-number-blocks', ['remaining' => 90], ['X-Device-Id' => $this->deviceIdentifier])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'NUMBER_BLOCK_NOT_NEEDED');
    }

    public function test_an_invoice_number_that_was_not_issued_to_the_representative_is_rejected(): void
    {
        $this->postJson('/api/v1/mobile/invoice-number-blocks', [], ['X-Device-Id' => $this->deviceIdentifier])->assertCreated();

        $item = $this->invoiceItem((string) Str::ulid());
        $item['payload']['invoice_number'] = 'INV-OTHER-'.date('Y').'-000001';

        $this->sync([$item])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'INVOICE_NUMBER_NOT_ALLOWED');
        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    public function test_a_reserved_number_cannot_be_used_by_two_invoices(): void
    {
        $block = $this->postJson('/api/v1/mobile/invoice-number-blocks', [], ['X-Device-Id' => $this->deviceIdentifier])->json('data');
        $number = sprintf('INV-REP01-%d-%06d', $block['year'], 3);

        $first = $this->invoiceItem((string) Str::ulid());
        $first['payload']['invoice_number'] = $number;
        $this->sync([$first])->assertJsonPath('data.results.0.status', 'processed');

        $second = $this->invoiceItem((string) Str::ulid());
        $second['payload']['invoice_number'] = $number;
        $this->sync([$second])
            ->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.error_code', 'INVOICE_NUMBER_USED');
    }

    /**
     * @return array<string, mixed>
     */
    private function creditItemWithPayments(string $clientId): array
    {
        $item = $this->invoiceItem($clientId);
        $item['payload']['sale_type'] = 'credit';
        $item['payload']['customer_id'] = $this->customer([
            'default_sales_representative_id' => $this->representativeId,
            'is_credit_allowed' => true, 'credit_limit' => '10000', 'credit_days' => 14,
        ])->ulid;
        $account = fn (int $id): string => DB::table('cash_bank_accounts')->where('id', $id)->value('ulid');
        $float = $account($this->representativeCashAccountId($this->representativeId));
        $item['payload']['payments'] = [
            ['payment_method_code' => 'CASH', 'cash_bank_account_id' => $float, 'amount' => '50.00'],
            ['payment_method_code' => 'CHEQUE', 'cash_bank_account_id' => $float, 'amount' => '60.00', 'reference' => '445566', 'cheque_date' => '2026-12-20'],
            ['payment_method_code' => 'BANK_TRANSFER', 'cash_bank_account_id' => $account($this->bankAccountId()), 'amount' => '30.00', 'reference' => 'TRF-1'],
        ];

        return $item;
    }

    public function test_a_credit_sale_records_part_payments_by_several_methods(): void
    {
        $clientId = (string) Str::ulid();
        $item = $this->creditItemWithPayments($clientId);

        $this->sync([$item])->assertJsonPath('data.results.0.status', 'processed');
        $this->sync([$item])->assertJsonPath('data.results.0.status', 'duplicate');

        $invoice = DB::table('sales_invoices')->where('client_reference', $clientId)->first();
        $this->assertSame('partial', $invoice->payment_status);
        $this->assertSame('140.00', $invoice->amount_paid);
        $this->assertSame('100.00', $invoice->balance_due);
        $this->assertSame(1, DB::table('customer_receipts')->count());
        $this->assertSame(3, DB::table('customer_receipt_payments')->count());
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();

        Sanctum::actingAs($this->userWithPermissions(['sales.invoices.view', 'sales.invoices.view_all']));
        $ulid = $invoice->ulid;
        $this->getJson("/api/v1/sales/invoices/{$ulid}")->assertOk()
            ->assertJsonCount(3, 'data.payments')
            ->assertJsonPath('data.payments.1.reference', '445566')
            ->assertJsonPath('data.payments.1.cheque_date', '2026-12-20');
    }

    public function test_part_payments_need_the_receipt_permission(): void
    {
        $item = $this->creditItemWithPayments((string) Str::ulid());
        $permissionId = DB::table('permissions')->where('code', 'collections.receipts.create')->value('id');
        DB::table('permission_role')->where('permission_id', $permissionId)->delete();
        app(PermissionResolver::class)->flush();

        $this->sync([$item])->assertJsonPath('data.results.0.error_code', 'PAYMENT_NOT_ALLOWED');

        $this->assertSame(0, DB::table('sales_invoices')->count());
    }
}
