<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Models\Product;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class SupplierInvoiceAndPaymentTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private const PERMISSIONS = ['purchasing.view', 'purchasing.create', 'purchasing.post', 'purchasing.payments.create'];

    private Supplier $supplier;

    private Warehouse $store;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->supplier = Supplier::factory()->create(['credit_days' => 30]);
        $this->store = $this->warehouse(['warehouse_type' => WarehouseType::RawMaterial]);
        $this->rice = $this->product(attributes: ['product_type' => ProductType::RawMaterial]);
        $this->actingWithPermissions(self::PERMISSIONS);
    }

    private function postedGrn(string $quantity = '25', string $cost = '880.00'): string
    {
        $id = $this->postJson('/api/v1/purchasing/grns', [
            'supplier_id' => $this->supplier->ulid, 'warehouse_id' => $this->store->ulid, 'received_date' => '2026-12-05',
            'items' => [['product_id' => $this->rice->ulid, 'quantity' => $quantity, 'unit_cost' => $cost]],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/purchasing/grns/{$id}/post")->assertOk();

        return $id;
    }

    /** @return array<string, mixed> */
    private function invoicePayload(string $grnId, string $quantity = '25', string $number = 'SUP-1001'): array
    {
        return [
            'supplier_id' => $this->supplier->ulid, 'supplier_invoice_number' => $number, 'invoice_date' => '2026-12-06',
            'items' => [['grn_id' => $grnId, 'line_number' => 1, 'quantity' => $quantity]],
        ];
    }

    private function balance(string $code): string
    {
        $id = $this->accountId($code);

        return (string) DB::table('journal_entry_lines')->where('account_id', $id)->selectRaw('COALESCE(SUM(debit - credit), 0) AS b')->value('b');
    }

    private function cashAccount(): string
    {
        return $this->getJson('/api/v1/purchasing/payment-options')->assertOk()->json('data.cash_bank_accounts.0.id');
    }

    private function method(): string
    {
        return $this->getJson('/api/v1/purchasing/payment-options')->json('data.payment_methods.0.code');
    }

    public function test_invoice_clears_goods_received_not_invoiced_into_accounts_payable(): void
    {
        $grn = $this->postedGrn();
        $draft = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.grand_total', '22000.00')
            ->assertJsonPath('data.due_date', '2027-01-05');

        $this->postJson('/api/v1/purchasing/invoices/'.$draft->json('data.id').'/post')
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.balance_due', '22000.00');

        $this->assertSame('0.00', number_format((float) $this->balance('2020'), 2, '.', ''), 'GRN clearing is settled.');
        $this->getJson('/api/v1/purchasing/payables')->assertOk()->assertJsonPath('data.0.balance', '22000.00');
        $this->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->ulid.'/uninvoiced-lines')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_line_cannot_be_invoiced_beyond_the_received_quantity_or_twice_for_one_supplier_number(): void
    {
        $grn = $this->postedGrn();
        $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '26'))->assertStatus(422)->assertJsonPath('error.code', 'INVOICE_EXCEEDS_RECEIVED');

        $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '10'))->assertCreated();
        $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '10'))->assertStatus(409)->assertJsonPath('error.code', 'SUPPLIER_INVOICE_DUPLICATE');
    }

    public function test_partial_invoices_share_one_grn_line_and_posting_checks_what_is_left(): void
    {
        $grn = $this->postedGrn();
        $a = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '20', 'A'))->assertCreated()->json('data.id');
        $b = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '20', 'B'))->assertCreated()->json('data.id');

        $this->postJson("/api/v1/purchasing/invoices/{$a}/post")->assertOk();
        $this->postJson("/api/v1/purchasing/invoices/{$b}/post")->assertStatus(422)->assertJsonPath('error.code', 'INVOICE_EXCEEDS_RECEIVED');
        $this->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->ulid.'/uninvoiced-lines')->assertJsonPath('data.0.remaining_quantity', '5.0000');
    }

    public function test_payment_is_allocated_and_settles_invoices_oldest_first(): void
    {
        $grn = $this->postedGrn();
        $first = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '10', 'A'))->json('data.id');
        $second = $this->postJson('/api/v1/purchasing/invoices', ['invoice_date' => '2026-12-08'] + $this->invoicePayload($grn, '15', 'B'))->json('data.id');
        $this->postJson("/api/v1/purchasing/invoices/{$first}/post");
        $this->postJson("/api/v1/purchasing/invoices/{$second}/post");

        $this->postJson('/api/v1/purchasing/payments', [
            'supplier_id' => $this->supplier->ulid, 'payment_date' => '2026-12-10', 'payment_method_id' => $this->method(),
            'cash_bank_account_id' => $this->cashAccount(), 'amount' => '10000.00', 'auto_allocate' => true,
        ])->assertCreated()->assertJsonPath('data.allocated_amount', '10000.00')->assertJsonPath('data.unallocated_amount', '0.00');

        $this->getJson("/api/v1/purchasing/invoices/{$first}")->assertJsonPath('data.balance_due', '0.00')->assertJsonPath('data.payment_status', 'paid');
        $this->getJson("/api/v1/purchasing/invoices/{$second}")->assertJsonPath('data.balance_due', '12000.00')->assertJsonPath('data.payment_status', 'partial');
        $this->getJson('/api/v1/purchasing/payables')->assertJsonPath('data.0.balance', '12000.00');
    }

    public function test_allocation_cannot_exceed_the_invoice_balance_or_the_payment(): void
    {
        $grn = $this->postedGrn();
        $invoice = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '5'))->json('data.id');
        $this->postJson("/api/v1/purchasing/invoices/{$invoice}/post");

        $payload = [
            'supplier_id' => $this->supplier->ulid, 'payment_date' => '2026-12-10', 'payment_method_id' => $this->method(),
            'cash_bank_account_id' => $this->cashAccount(), 'amount' => '9000.00',
        ];
        $this->postJson('/api/v1/purchasing/payments', $payload + ['allocations' => [['purchase_invoice_id' => $invoice, 'amount' => '4500.00']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'ALLOCATION_EXCEEDS_BALANCE');
        $this->assertDatabaseCount('supplier_payments', 0);
    }

    public function test_reversing_a_payment_restores_the_invoice_and_reversing_an_invoice_needs_no_payments(): void
    {
        $grn = $this->postedGrn();
        $invoice = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '25'))->json('data.id');
        $this->postJson("/api/v1/purchasing/invoices/{$invoice}/post");
        $payment = $this->postJson('/api/v1/purchasing/payments', [
            'supplier_id' => $this->supplier->ulid, 'payment_date' => '2026-12-10', 'payment_method_id' => $this->method(),
            'cash_bank_account_id' => $this->cashAccount(), 'amount' => '22000.00',
            'allocations' => [['purchase_invoice_id' => $invoice, 'amount' => '22000.00']],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/purchasing/invoices/{$invoice}/reverse", ['reason' => 'wrong bill'])->assertStatus(409)->assertJsonPath('error.code', 'INVOICE_HAS_ALLOCATIONS');

        $this->postJson("/api/v1/purchasing/payments/{$payment}/reverse", ['reason' => 'bounced'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->getJson("/api/v1/purchasing/invoices/{$invoice}")->assertJsonPath('data.balance_due', '22000.00')->assertJsonPath('data.payment_status', 'unpaid');

        $this->postJson("/api/v1/purchasing/invoices/{$invoice}/reverse", ['reason' => 'wrong bill'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('0.00', $this->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->ulid.'/statement?date_from=2026-12-01&date_to=2026-12-31')->json('data.closing_balance'));
        $this->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->ulid.'/uninvoiced-lines')->assertJsonCount(1, 'data');
    }

    public function test_statement_lists_entries_with_a_running_balance(): void
    {
        $grn = $this->postedGrn();
        $invoice = $this->postJson('/api/v1/purchasing/invoices', $this->invoicePayload($grn, '25'))->json('data.id');
        $this->postJson("/api/v1/purchasing/invoices/{$invoice}/post");
        $this->postJson('/api/v1/purchasing/payments', [
            'supplier_id' => $this->supplier->ulid, 'payment_date' => '2026-12-10', 'payment_method_id' => $this->method(),
            'cash_bank_account_id' => $this->cashAccount(), 'amount' => '5000.00',
        ])->assertCreated()->assertJsonPath('data.unallocated_amount', '5000.00');

        $this->getJson('/api/v1/purchasing/suppliers/'.$this->supplier->ulid.'/statement?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.opening_balance', '0.00')
            ->assertJsonPath('data.entries.0.balance', '22000.00')
            ->assertJsonPath('data.entries.1.balance', '17000.00')
            ->assertJsonPath('data.closing_balance', '17000.00');
    }

    public function test_payments_and_invoices_need_their_permissions(): void
    {
        $this->actingWithPermissions(['purchasing.view']);
        $this->postJson('/api/v1/purchasing/invoices', [])->assertForbidden();
        $this->postJson('/api/v1/purchasing/payments', [])->assertForbidden();
        $this->getJson('/api/v1/purchasing/payables')->assertOk();
    }
}
