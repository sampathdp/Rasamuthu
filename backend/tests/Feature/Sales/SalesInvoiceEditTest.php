<?php

namespace Tests\Feature\Sales;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SalesInvoiceEditTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const PERMISSIONS = [
        'sales.invoices.create', 'sales.invoices.post', 'sales.invoices.edit', 'sales.invoices.view', 'sales.invoices.view_all',
        'collections.receipts.post', 'inventory.view_all',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_a_draft_is_rewritten_in_place_and_keeps_its_number(): void
    {
        $this->actingWithPermissions(self::PERMISSIONS);
        [$payload] = $this->payload('credit');
        $invoice = $this->postJson('/api/v1/sales/invoices', $payload)->assertCreated();
        $payload['items'][0]['quantity'] = '2';

        $this->edit($invoice->json('data.id'), $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $invoice->json('data.id'))
            ->assertJsonPath('data.invoice_number', $invoice->json('data.invoice_number'))
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.grand_total', '500.00')
            ->assertJsonCount(1, 'data.items');
    }

    public function test_editing_a_posted_invoice_reverses_it_and_posts_a_replacement(): void
    {
        $this->actingWithPermissions(self::PERMISSIONS);
        [$payload, $product, $warehouse] = $this->payload('cash');
        $original = $this->postJson('/api/v1/sales/invoices', ['post' => true] + $payload)->assertCreated();
        $payload['items'][0]['quantity'] = '2';

        $replacement = $this->edit($original->json('data.id'), ['post' => true, 'reason' => 'Wrong quantity'] + $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.grand_total', '500.00');

        $this->assertNotSame($original->json('data.invoice_number'), $replacement->json('data.invoice_number'));
        $this->getJson('/api/v1/sales/invoices/'.$original->json('data.id'))->assertJsonPath('data.status', 'reversed');
        $this->assertSame('38.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
        $this->assertAllJournalsBalanced();
    }

    public function test_editing_a_posted_invoice_needs_a_reason_and_changes_nothing_without_one(): void
    {
        $this->actingWithPermissions(self::PERMISSIONS);
        [$payload] = $this->payload('credit');
        $invoice = $this->postJson('/api/v1/sales/invoices', ['post' => true] + $payload)->assertCreated();

        $this->edit($invoice->json('data.id'), ['post' => true] + $payload)->assertJsonPath('error.code', 'EDIT_REASON_REQUIRED');
        $this->getJson('/api/v1/sales/invoices/'.$invoice->json('data.id'))->assertJsonPath('data.status', 'posted');
    }

    public function test_editing_needs_the_edit_permission(): void
    {
        $this->actingWithPermissions(array_values(array_diff(self::PERMISSIONS, ['sales.invoices.edit'])));
        [$payload] = $this->payload('credit');
        $invoice = $this->postJson('/api/v1/sales/invoices', $payload)->assertCreated();

        $this->edit($invoice->json('data.id'), $payload)->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function edit(string $id, array $data): TestResponse
    {
        return $this->putJson("/api/v1/sales/invoices/{$id}", $data, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /**
     * @return array{0: array<string, mixed>, 1: Product, 2: Warehouse}
     */
    private function payload(string $saleType): array
    {
        $product = $this->product('250.0000');
        $warehouse = $this->warehouse();
        $customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '10000.00', 'credit_days' => 7]);
        $this->receiveStock($product, $warehouse, '40', '150');

        return [[
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'sale_type' => $saleType,
            'invoice_date' => '2026-12-05',
            'items' => [['product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'quantity' => '4']],
        ], $product, $warehouse];
    }
}
