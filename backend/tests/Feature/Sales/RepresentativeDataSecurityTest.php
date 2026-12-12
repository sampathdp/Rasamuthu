<?php

namespace Tests\Feature\Sales;

use App\Modules\AccessControl\Support\PermissionRegistry;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Models\SalesInvoice;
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
        $this->receiveStock($product, $this->warehouse(), '10', '55');
        Sanctum::actingAs($this->representativeUser(self::REP_PERMISSIONS));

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
        $this->actingWithPermissions(['master_data.products.view', 'inventory.view', 'inventory.costs.view']);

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
}
