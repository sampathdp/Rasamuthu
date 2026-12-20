<?php

namespace Tests\Feature\Sales;

use App\Modules\AccessControl\Support\PermissionRegistry;
use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Regression tests for the two critical findings of the mobile implementation review:
 * invoice IDOR between representatives, and cost/valuation fields in representative responses.
 */
class RepresentativeDataSecurityTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    /** Permissions of the default sales_representative role that matter here. */
    private const REP_PERMISSIONS = ['master_data.products.view', 'inventory.view', 'sales.invoices.view', 'sales.invoices.create'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    private function invoiceOf(SalesRepresentative $representative): SalesInvoice
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');

        return $this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '1']], 'cash',
            ['sales_representative_id' => $representative->id]);
    }

    public function test_a_representative_cannot_read_another_representatives_invoice_by_id(): void
    {
        $otherRepresentative = $this->representative();
        $foreignInvoice = $this->invoiceOf($otherRepresentative);

        $user = $this->representativeUser(self::REP_PERMISSIONS);
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/sales/invoices/{$foreignInvoice->ulid}")
            ->assertNotFound()
            ->assertJsonMissing(['invoice_number' => $foreignInvoice->invoice_number]);
    }

    public function test_a_representative_can_read_their_own_invoice(): void
    {
        $user = $this->representativeUser(self::REP_PERMISSIONS);
        $own = $this->invoiceOf(SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail());
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/sales/invoices/{$own->ulid}")
            ->assertOk()
            ->assertJsonPath('data.invoice_number', $own->invoice_number);
    }

    public function test_a_user_without_a_linked_representative_cannot_read_any_invoice_without_view_all(): void
    {
        $invoice = $this->invoiceOf($this->representative());
        $this->actingWithPermissions(['sales.invoices.view']);

        $this->getJson("/api/v1/sales/invoices/{$invoice->ulid}")->assertNotFound();
    }

    public function test_view_all_users_can_read_any_invoice(): void
    {
        $invoice = $this->invoiceOf($this->representative());
        $this->actingWithPermissions(['sales.invoices.view', 'sales.invoices.view_all']);

        $this->getJson("/api/v1/sales/invoices/{$invoice->ulid}")->assertOk();
    }

    public function test_out_of_scope_users_cannot_post_cancel_or_reverse_another_representatives_invoice(): void
    {
        $foreignInvoice = $this->invoiceOf($this->representative());
        $user = $this->representativeUser([...self::REP_PERMISSIONS, 'sales.invoices.post', 'sales.invoices.cancel']);
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/sales/invoices/{$foreignInvoice->ulid}/post", [], ['Idempotency-Key' => (string) str()->uuid()])->assertNotFound();
        $this->postJson("/api/v1/sales/invoices/{$foreignInvoice->ulid}/cancel", ['reason' => 'probe'])->assertNotFound();
        $this->postJson("/api/v1/sales/invoices/{$foreignInvoice->ulid}/reverse", ['reason' => 'probe'], ['Idempotency-Key' => (string) str()->uuid()])->assertNotFound();

        $this->assertSame('draft', $foreignInvoice->fresh()->status->value);
    }

    public function test_representatives_do_not_receive_product_standard_cost(): void
    {
        $product = $this->product('100.0000', ['standard_cost' => '42.5000']);
        Sanctum::actingAs($this->representativeUser(self::REP_PERMISSIONS));

        $response = $this->getJson("/api/v1/master-data/products/{$product->ulid}")->assertOk();
        $this->assertArrayNotHasKey('standard_cost', $response->json('data'));

        $list = $this->getJson('/api/v1/master-data/products')->assertOk();
        foreach ($list->json('data') as $row) {
            $this->assertArrayNotHasKey('standard_cost', $row);
        }
    }

    public function test_representatives_do_not_receive_stock_valuation_or_movement_costs(): void
    {
        $product = $this->product();
        $user = $this->representativeUser(self::REP_PERMISSIONS);
        $this->receiveStock($product, $this->ownWarehouseOf($user), '10', '55');
        Sanctum::actingAs($user);

        $balances = $this->getJson('/api/v1/inventory/balances')->assertOk()->json('data');
        $this->assertNotEmpty($balances);
        foreach ($balances as $row) {
            $this->assertArrayNotHasKey('average_unit_cost', $row);
            $this->assertArrayNotHasKey('total_value', $row);
            $this->assertArrayHasKey('quantity', $row);
        }

        $movements = $this->getJson('/api/v1/inventory/movements')->assertOk()->json('data');
        $this->assertNotEmpty($movements);
        foreach ($movements as $row) {
            $this->assertArrayNotHasKey('unit_cost', $row);
            $this->assertArrayNotHasKey('total_cost', $row);
        }
    }

    public function test_users_with_the_cost_permission_still_receive_cost_fields(): void
    {
        $product = $this->product('100.0000', ['standard_cost' => '42.5000']);
        $this->receiveStock($product, $this->warehouse(), '10', '55');
        $this->actingWithPermissions(['master_data.products.view', 'inventory.view', 'inventory.view_all', 'inventory.costs.view']);

        $this->getJson("/api/v1/master-data/products/{$product->ulid}")->assertOk()->assertJsonPath('data.standard_cost', '42.500000');
        $balance = $this->getJson('/api/v1/inventory/balances')->assertOk()->json('data.0');
        $this->assertArrayHasKey('average_unit_cost', $balance);
        $this->assertArrayHasKey('total_value', $balance);
    }

    public function test_the_default_sales_representative_role_does_not_hold_the_cost_permission(): void
    {
        $roles = PermissionRegistry::defaultRoles();

        $this->assertNotContains('inventory.costs.view', $roles['sales_representative']['permissions']);
        $this->assertContains('inventory.costs.view', $roles['accountant']['permissions']);
    }

    private function receiptOf(SalesRepresentative $representative): CustomerReceipt
    {
        $service = app(CustomerReceiptService::class);

        return $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer()->id,
            'receipt_date' => '2026-12-06',
            'sales_representative_id' => $representative->id,
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '100.00']],
        ]));
    }

    private function expenseOf(SalesRepresentative $representative): Expense
    {
        return app(ExpenseService::class)->submit([
            'branch_id' => $this->branch->id,
            'expense_category_id' => DB::table('expense_categories')->where('code', 'FUEL')->value('id'),
            'expense_date' => '2026-12-05',
            'net_amount' => '500.00',
            'paid_from_account_id' => $this->cashAccountId(),
            'sales_representative_id' => $representative->id,
            'origin' => 'web',
        ]);
    }

    public function test_a_representative_cannot_read_or_reverse_another_representatives_receipt(): void
    {
        $foreign = $this->receiptOf($this->representative());
        Sanctum::actingAs($this->representativeUser(['collections.receipts.view', 'collections.receipts.reverse']));

        $this->getJson("/api/v1/collections/receipts/{$foreign->ulid}")
            ->assertNotFound()
            ->assertJsonMissing(['receipt_number' => $foreign->receipt_number]);
        $this->postJson("/api/v1/collections/receipts/{$foreign->ulid}/reverse", ['reason' => 'probe'], ['Idempotency-Key' => (string) str()->uuid()])
            ->assertNotFound();

        $this->assertSame('posted', $foreign->fresh()->status->value);
    }

    public function test_a_representative_can_read_their_own_receipt_and_view_all_users_any_receipt(): void
    {
        $user = $this->representativeUser(['collections.receipts.view']);
        $own = $this->receiptOf(SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail());
        Sanctum::actingAs($user);
        $this->getJson("/api/v1/collections/receipts/{$own->ulid}")->assertOk()->assertJsonPath('data.receipt_number', $own->receipt_number);

        $this->actingWithPermissions(['collections.receipts.view', 'collections.receipts.view_all']);
        $this->getJson("/api/v1/collections/receipts/{$own->ulid}")->assertOk();
    }

    public function test_a_representative_cannot_read_or_act_on_another_representatives_expense(): void
    {
        $foreign = $this->expenseOf($this->representative());
        Sanctum::actingAs($this->representativeUser(['expenses.view', 'expenses.approve']));

        $this->getJson("/api/v1/expenses/{$foreign->ulid}")->assertNotFound();
        $this->postJson("/api/v1/expenses/{$foreign->ulid}/approve")->assertNotFound();

        $this->assertSame('submitted', $foreign->fresh()->status->value);
    }

    public function test_a_representative_records_web_expenses_only_under_their_own_name(): void
    {
        $other = $this->representative();
        $user = $this->representativeUser(['expenses.create', 'expenses.view']);
        Sanctum::actingAs($user);
        $payload = [
            'branch_id' => $this->branch->id,
            'expense_category_id' => DB::table('expense_categories')->where('code', 'FUEL')->value('id'),
            'expense_date' => '2026-12-05',
            'net_amount' => '250.00',
            'paid_from_account_id' => $this->cashAccountId(),
        ];

        $this->postJson('/api/v1/expenses', $payload + ['sales_representative_id' => $other->id])->assertForbidden();

        $id = $this->postJson('/api/v1/expenses', $payload)->assertCreated()->json('data.id');
        $this->assertSame(
            SalesRepresentative::query()->where('user_id', $user->id)->value('id'),
            DB::table('expenses')->where('ulid', $id)->value('sales_representative_id'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function webInvoicePayload(Customer $customer, array $line = [], array $extra = []): array
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');

        return $extra + [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'sale_type' => 'cash',
            'invoice_date' => '2026-12-05',
            'items' => [$line + ['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => '1']],
        ];
    }

    public function test_a_representative_creates_web_invoices_only_for_themselves_and_their_customers(): void
    {
        $other = $this->representative();
        $user = $this->representativeUser(self::REP_PERMISSIONS);
        $ownId = (int) SalesRepresentative::query()->where('user_id', $user->id)->value('id');
        $ownWarehouse = $this->ownWarehouseOf($user);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($this->customer(['default_sales_representative_id' => $other->id])))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CUSTOMER_NOT_ASSIGNED');

        $ownCustomer = $this->customer(['default_sales_representative_id' => $ownId]);
        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($ownCustomer, extra: ['sales_representative_id' => $other->id, 'warehouse_id' => $ownWarehouse->id]))
            ->assertForbidden();

        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($ownCustomer))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'WAREHOUSE_NOT_ALLOWED');

        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($ownCustomer, extra: ['warehouse_id' => $ownWarehouse->id]))
            ->assertCreated()
            ->assertJsonPath('data.sales_representative.code', SalesRepresentative::query()->whereKey($ownId)->value('code'));
    }

    public function test_a_representative_adds_and_edits_only_their_own_customers(): void
    {
        $other = $this->representative();
        $user = $this->representativeUser(PermissionRegistry::defaultRoles()['sales_representative']['permissions']);
        $own = SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail();
        $branch = DB::table('branches')->where('is_active', true)->value('ulid');
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/v1/master-data/customers', ['name' => 'New Shop', 'branch_id' => $branch])
            ->assertCreated()
            ->assertJsonPath('data.sales_representative.code', $own->code)
            ->json('data.id');
        $this->patchJson("/api/v1/master-data/customers/{$id}", ['phone' => '0771234567'])
            ->assertOk()
            ->assertJsonPath('data.phone', '0771234567');

        $foreign = $this->customer(['default_sales_representative_id' => $other->id]);
        $this->patchJson("/api/v1/master-data/customers/{$foreign->ulid}", ['phone' => '0771234567'])->assertNotFound();
        $terms = ['is_credit_allowed' => true, 'credit_limit' => '5000', 'credit_days' => 14];
        $this->putJson("/api/v1/master-data/customers/{$id}/credit", $terms)
            ->assertOk()
            ->assertJsonPath('data.credit.is_credit_allowed', true);
        $this->postJson("/api/v1/master-data/customers/{$id}/opening-balance", ['amount' => '250.00'])->assertCreated();
        $this->putJson("/api/v1/master-data/customers/{$foreign->ulid}/credit", $terms)->assertNotFound();
        $this->postJson("/api/v1/master-data/customers/{$foreign->ulid}/opening-balance", ['amount' => '250.00'])->assertNotFound();
    }

    public function test_a_representative_cannot_set_fields_outside_the_mobile_customer_form(): void
    {
        $user = $this->representativeUser(PermissionRegistry::defaultRoles()['sales_representative']['permissions']);
        $ownId = (int) SalesRepresentative::query()->where('user_id', $user->id)->value('id');
        $customer = $this->customer(['default_sales_representative_id' => $ownId]);
        $customer->contacts()->create(['name' => 'Kamal', 'designation' => 'Owner']);
        $branch = DB::table('branches')->where('is_active', true)->value('ulid');
        $url = "/api/v1/master-data/customers/{$customer->ulid}";
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/master-data/customers', ['name' => 'New Shop', 'branch_id' => $branch, 'code' => 'MINE-1'])
            ->assertForbidden();
        $this->patchJson($url, ['code' => 'MINE-2'])->assertForbidden();
        $this->patchJson($url, ['latitude' => 6.9, 'longitude' => 79.8])->assertForbidden();
        $this->patchJson($url, ['contacts' => [['name' => 'Someone else']]])->assertForbidden();
        $this->postJson("{$url}/deactivate")->assertForbidden();

        // Sending back what is already stored is not a change.
        $this->patchJson($url, ['code' => $customer->code, 'price_list_id' => null, 'contacts' => [['name' => 'Kamal']], 'notes' => 'Call first'])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Call first')
            ->assertJsonPath('data.contacts.0.designation', 'Owner');
    }

    public function test_changing_the_price_on_a_web_invoice_needs_the_price_override_permission(): void
    {
        $customer = $this->customer();
        $this->actingWithPermissions(['sales.invoices.create']);

        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($customer, ['unit_price' => '150.0000']))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PRICE_OVERRIDE_NOT_ALLOWED');

        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($customer, ['unit_price' => '100.0000']))
            ->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', '100.0000');

        $this->actingWithPermissions(['sales.invoices.create', 'sales.prices.override']);
        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($customer, ['unit_price' => '150.0000']))
            ->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', '150.0000');
    }

    public function test_free_issue_lines_on_web_invoices_need_the_free_issue_permission(): void
    {
        $customer = $this->customer();
        $this->actingWithPermissions(['sales.invoices.create']);

        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($customer, ['is_free_issue' => true]))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FREE_ISSUE_NOT_ALLOWED');
        $this->assertSame(0, SalesInvoice::query()->count());

        $this->actingWithPermissions(['sales.invoices.create', 'sales.free_issue.create']);
        $this->postJson('/api/v1/sales/invoices', $this->webInvoicePayload($customer, ['is_free_issue' => true]))->assertCreated();
    }

    public function test_the_default_sales_representative_role_holds_no_scope_or_override_permissions(): void
    {
        $roles = PermissionRegistry::defaultRoles();

        foreach (['collections.receipts.view_all', 'expenses.view_all', 'sales.prices.override', 'sales.free_issue.create'] as $code) {
            $this->assertNotContains($code, $roles['sales_representative']['permissions'], $code);
        }
        $this->assertContains('collections.receipts.view_all', $roles['accountant']['permissions']);
        $this->assertContains('expenses.view_all', $roles['sales_manager']['permissions']);
    }
}
