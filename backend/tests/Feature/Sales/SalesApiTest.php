<?php

namespace Tests\Feature\Sales;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SalesApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_invoice_lifecycle_over_http_including_receipt_and_reports(): void
    {
        $this->actingWithPermissions([
            'sales.invoices.create', 'sales.invoices.post', 'sales.invoices.view', 'sales.invoices.view_all',
            'collections.receipts.post', 'collections.receipts.view', 'reports.sales.view', 'reports.receivables.view',
        ]);
        $product = $this->product('250.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '10000.00', 'credit_days' => 7]);
        $this->receiveStock($product, $warehouse, '40', '150');

        $invoice = $this->postJson('/api/v1/sales/invoices', [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'sale_type' => 'credit',
            'invoice_date' => '2026-12-05',
            'post' => true,
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => '4', 'discount_amount' => '50.00']],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.grand_total', '950.00')
            ->assertJsonPath('data.customer.id', $customer->ulid);

        $this->assertMatchesRegularExpression('/^INV-2026-\d{6}$/', $invoice->json('data.invoice_number'));
        $this->assertArrayNotHasKey('customer_id', $invoice->json('data'), 'Internal ids must not leak.');

        $this->getJson('/api/v1/sales/invoices')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson('/api/v1/collections/receipts', [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '400.00']],
            'allocations' => [['sales_invoice_id' => $invoice->json('data.id'), 'amount' => '400.00']],
        ])->assertCreated();

        $this->getJson('/api/v1/sales/invoices/'.$invoice->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'partial')
            ->assertJsonPath('data.balance_due', '550.00');

        $this->getJson('/api/v1/reports/sales-summary?date_from=2026-12-01&date_to=2026-12-31&group_by=customer')->assertOk();
        $aging = $this->getJson('/api/v1/reports/receivables-aging?as_of=2027-01-20')->assertOk();
        $this->assertStringContainsString('550.00', $aging->getContent());
    }

    public function test_sales_representatives_only_see_their_own_invoices(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $customer = $this->customer();
        $this->receiveStock($product, $warehouse, '10', '50');
        $this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '1']], 'cash');

        $this->actingWithPermissions(['sales.invoices.view']);
        $this->getJson('/api/v1/sales/invoices')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_invoice_validation_reports_each_invalid_field(): void
    {
        $this->actingWithPermissions(['sales.invoices.create']);

        $this->postJson('/api/v1/sales/invoices', [
            'sale_type' => 'barter',
            'invoice_date' => '05/12/2026',
            'items' => [['quantity' => '-1']],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['branch_id', 'customer_id', 'warehouse_id', 'sale_type', 'invoice_date', 'items.0.product_id', 'items.0.quantity']]]);
    }

    public function test_expense_requires_approval_before_posting_and_posts_a_balanced_journal(): void
    {
        $this->actingWithPermissions(['expenses.create', 'expenses.view', 'expenses.view_all', 'expenses.approve', 'expenses.post']);

        $expense = $this->postJson('/api/v1/expenses', [
            'branch_id' => $this->branch->id,
            'expense_category_id' => DB::table('expense_categories')->where('code', 'FUEL')->value('id'),
            'expense_date' => '2026-12-05',
            'net_amount' => '7500.00',
            'paid_from_account_id' => $this->cashAccountId(),
            'description' => 'Diesel for route lorry',
        ])->assertCreated();

        $id = $expense->json('data.id');
        $this->postJson("/api/v1/expenses/{$id}/post")->assertStatus(409)->assertJsonPath('error.code', 'EXPENSE_NOT_APPROVED');
        $this->postJson("/api/v1/expenses/{$id}/approve")->assertForbidden()->assertJsonPath('error.code', 'EXPENSE_SELF_APPROVAL');
        $this->actingWithPermissions(['expenses.view', 'expenses.view_all', 'expenses.approve', 'expenses.post']);
        $this->postJson("/api/v1/expenses/{$id}/approve")->assertOk();
        $this->postJson("/api/v1/expenses/{$id}/post")->assertOk();

        $this->assertSame('7500.00', $this->ledgerBalance('6010'));
        $this->assertSame('-7500.00', $this->ledgerBalance('1010'));
        $this->assertAllJournalsBalanced();
    }

    public function test_invoice_accepts_public_ulids_for_references_and_returns_the_warehouse(): void
    {
        $this->actingWithPermissions(['sales.invoices.create', 'sales.invoices.post', 'sales.invoices.view', 'sales.invoices.view_all', 'inventory.view', 'inventory.view_all']);
        $product = $this->product('250.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer();
        $this->receiveStock($product, $warehouse, '10', '150');

        $this->postJson('/api/v1/sales/invoices', [
            'branch_id' => $this->branch->ulid,
            'customer_id' => $customer->ulid,
            'warehouse_id' => $warehouse->ulid,
            'sale_type' => 'cash',
            'invoice_date' => '2026-12-05',
            'post' => true,
            'items' => [['product_id' => $product->ulid, 'unit_id' => DB::table('units_of_measure')->where('id', $product->base_unit_id)->value('ulid'), 'quantity' => '2']],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.warehouse.id', $warehouse->ulid)
            ->assertJsonPath('data.items.0.product_id', $product->ulid);

        $this->getJson('/api/v1/sales/invoices?customer_id='.$customer->ulid)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/inventory/balances?warehouse_id='.$warehouse->ulid)
            ->assertOk()
            ->assertJsonPath('data.0.product_id', $product->ulid)
            ->assertJsonPath('data.0.quantity', '8.0000');
    }

    public function test_an_unknown_ulid_reference_fails_validation(): void
    {
        $this->actingWithPermissions(['sales.invoices.create']);

        $this->postJson('/api/v1/sales/invoices', [
            'branch_id' => $this->branch->ulid,
            'customer_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ',
            'warehouse_id' => $this->warehouse()->ulid,
            'sale_type' => 'cash',
            'invoice_date' => '2026-12-05',
            'items' => [['product_id' => $this->product()->ulid, 'unit_id' => $this->unitId('PCS'), 'quantity' => '1']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['customer_id'], 'error.details');
    }
}
