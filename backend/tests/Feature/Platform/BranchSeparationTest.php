<?php

namespace Tests\Feature\Platform;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Branch;
use App\Modules\Customers\Models\Customer;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class BranchSeparationTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Branch $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->other = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'RSM']);
    }

    public function test_stock_of_another_branchs_product_cannot_enter_a_warehouse(): void
    {
        $product = $this->product(attributes: ['branch_id' => $this->other->id]);

        $this->assertBranchMismatch(fn () => $this->receiveStock($product, $this->warehouse(), '10', '50'));
    }

    public function test_invoice_rejects_a_product_of_another_branch(): void
    {
        $product = $this->product(attributes: ['branch_id' => $this->other->id]);

        $this->assertBranchMismatch(fn () => $this->draftInvoice($this->customer(), $this->warehouse(), [['product' => $product, 'quantity' => '1']]));
    }

    public function test_invoice_rejects_a_customer_of_another_branch(): void
    {
        $product = $this->product(attributes: ['branch_id' => $this->branch->id]);
        $customer = Customer::factory()->create(['branch_id' => $this->other->id]);

        $this->assertBranchMismatch(fn () => $this->draftInvoice($customer, $this->warehouse(), [['product' => $product, 'quantity' => '1']]));
    }

    public function test_product_list_can_be_limited_to_one_branch_and_keeps_shared_products(): void
    {
        $own = $this->product(attributes: ['branch_id' => $this->branch->id]);
        $shared = $this->product();
        $foreign = $this->product(attributes: ['branch_id' => $this->other->id]);
        $this->actingWithPermissions(['master_data.products.view']);

        $codes = $this->getJson('/api/v1/master-data/products?branch_id='.$this->branch->ulid)->assertOk()->json('data.*.code');

        $this->assertContains($own->code, $codes);
        $this->assertContains($shared->code, $codes);
        $this->assertNotContains($foreign->code, $codes);
    }

    public function test_invoice_carries_the_identity_of_its_own_branch(): void
    {
        $this->branch->update(['legal_name' => 'Alipancha Sweet House', 'vat_registration_number' => 'VAT-1']);
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');
        $invoice = $this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '1']]);
        Sanctum::actingAs($this->superAdministrator());

        $this->getJson("/api/v1/sales/invoices/{$invoice->ulid}")->assertOk()
            ->assertJsonPath('data.branch.legal_name', 'Alipancha Sweet House')
            ->assertJsonPath('data.branch.vat_registration_number', 'VAT-1');
    }

    private function assertBranchMismatch(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected the record of another branch to be rejected.');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('another branch', $exception->getMessage());
        }
    }
}
