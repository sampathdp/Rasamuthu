<?php

namespace Tests\Feature\Banking;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Warehouses\Enums\WarehouseType;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Received cheques go in hand, deposited, cleared or returned; issued cheques are written by
 * supplier payments. Every step keeps the ledgers balanced and the customer sub-ledger equal
 * to the receivables control account.
 */
class ChequeRegisterTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MANAGE = ['accounting.cheques.view', 'accounting.cheques.manage'];

    private Customer $customer;

    private SalesInvoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '50000.00', 'credit_days' => 30]);
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '50', '60');
        $this->invoice = app(SalesInvoiceService::class)->post(
            $this->draftInvoice($this->customer, $warehouse, [['product' => $product, 'quantity' => '5']], 'credit', ['invoice_date' => '2026-12-02'])
        );
    }

    /** @param array<string, mixed> $tender */
    private function chequeReceipt(array $tender = []): CustomerReceipt
    {
        $service = app(CustomerReceiptService::class);
        $receipt = $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [$tender + ['payment_method_id' => $this->paymentMethodId('CHEQUE'), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '500.00', 'reference' => '000123']],
        ]));

        return $service->autoAllocate($receipt);
    }

    private function chequeId(CustomerReceipt $receipt): string
    {
        return (string) DB::table('cheques')->where('id', $receipt->payments()->value('cheque_id'))->value('ulid');
    }

    private function bankUlid(): string
    {
        return (string) DB::table('cash_bank_accounts')->where('id', $this->bankAccountId())->value('ulid');
    }

    public function test_a_cheque_tender_is_registered_in_hand(): void
    {
        $this->chequeReceipt();
        $this->actingWithPermissions(self::MANAGE);

        $this->getJson('/api/v1/accounting/cheques?direction=received')->assertOk()
            ->assertJsonPath('data.0.cheque_number', '000123')
            ->assertJsonPath('data.0.status', 'in_hand')
            ->assertJsonPath('data.0.amount', '500.00')
            ->assertJsonPath('data.0.customer.id', $this->customer->ulid)
            ->assertJsonPath('data.0.cheque_date', '2026-12-06')
            ->assertJsonPath('data.0.source.type', 'customer_receipt');
        $this->assertSame('0.00', number_format((float) $this->ledgerBalance('1200'), 2, '.', ''));
    }

    public function test_the_same_cheque_number_cannot_be_recorded_twice_for_a_customer(): void
    {
        $this->chequeReceipt();

        $this->expectExceptionMessage('already recorded');
        $this->chequeReceipt();
    }

    public function test_deposit_then_clear_moves_the_money_from_hand_to_the_bank(): void
    {
        $receipt = $this->chequeReceipt();
        $this->actingWithPermissions(self::MANAGE);
        $id = $this->chequeId($receipt);

        $this->postJson('/api/v1/accounting/cheques/deposit', ['cheque_ids' => [$id], 'bank_account_id' => $this->bankUlid(), 'deposit_date' => '2026-12-07', 'slip_number' => 'SL-77'])
            ->assertCreated()->assertJsonPath('data.total_amount', '500.00');

        $this->assertSame('500.0000', number_format((float) $this->ledgerBalance('1150'), 4, '.', ''), 'Deposited cheque waits in the clearing account.');
        $this->assertSame('500.00', number_format((float) $this->ledgerBalance('1010') + 500, 2, '.', ''), 'The custody account gave the cheque up.');

        $this->postJson("/api/v1/accounting/cheques/{$id}/clear", ['cleared_on' => '2026-12-09'])
            ->assertOk()->assertJsonPath('data.status', 'cleared')->assertJsonPath('data.deposit_number', DB::table('bank_deposits')->value('deposit_number'));

        $this->assertSame(0.0, (float) $this->ledgerBalance('1150'));
        $this->assertSame(500.0, (float) $this->ledgerBalance('1100'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_a_post_dated_cheque_cannot_be_deposited_early(): void
    {
        $receipt = $this->chequeReceipt(['cheque_date' => '2026-12-20']);
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/accounting/cheques/deposit', ['cheque_ids' => [$this->chequeId($receipt)], 'bank_account_id' => $this->bankUlid(), 'deposit_date' => '2026-12-07'])
            ->assertStatus(422)->assertJsonPath('error.code', 'CHEQUE_NOT_YET_DUE');
        $this->assertSame(0, DB::table('bank_deposits')->count());
    }

    public function test_a_returned_cheque_makes_the_customer_owe_again_and_reopens_the_invoice(): void
    {
        $receipt = $this->chequeReceipt();
        $this->actingWithPermissions(self::MANAGE);
        $id = $this->chequeId($receipt);
        $this->assertSame('0.00', (string) $this->invoice->fresh()->balance_due);

        $this->postJson('/api/v1/accounting/cheques/deposit', ['cheque_ids' => [$id], 'bank_account_id' => $this->bankUlid(), 'deposit_date' => '2026-12-07'])->assertCreated();
        $this->postJson("/api/v1/accounting/cheques/{$id}/return", ['returned_on' => '2026-12-10', 'reason' => 'Refer to drawer'])
            ->assertOk()->assertJsonPath('data.status', 'returned')->assertJsonPath('data.return_reason', 'Refer to drawer');

        $this->assertSame('500.00', (string) $this->invoice->fresh()->balance_due);
        $this->assertSame('unpaid', $this->invoice->fresh()->payment_status->value);
        $this->assertSame(0.0, (float) $this->ledgerBalance('1150'));
        $this->assertSame(500.0, (float) $this->ledgerBalance('1200'));
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();

        $this->postJson("/api/v1/accounting/cheques/{$id}/return", ['returned_on' => '2026-12-11', 'reason' => 'Again'])->assertStatus(409);
    }

    public function test_a_cheque_still_in_hand_can_be_returned_to_the_customer(): void
    {
        $receipt = $this->chequeReceipt();
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/accounting/cheques/'.$this->chequeId($receipt).'/return', ['returned_on' => '2026-12-08', 'reason' => 'Signature missing'])->assertOk();

        $this->assertSame(0.0, (float) $this->ledgerBalance('1010'));
        $this->assertSame('500.00', (string) $this->invoice->fresh()->balance_due);
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_a_receipt_whose_cheque_moved_cannot_be_reversed(): void
    {
        $receipt = $this->chequeReceipt();
        $this->actingWithPermissions(self::MANAGE);
        $this->postJson('/api/v1/accounting/cheques/deposit', ['cheque_ids' => [$this->chequeId($receipt)], 'bank_account_id' => $this->bankUlid(), 'deposit_date' => '2026-12-07'])->assertCreated();

        $this->expectExceptionMessage('already deposited');
        app(CustomerReceiptService::class)->reverse($receipt, 'mistake');
    }

    public function test_issued_cheques_follow_the_supplier_payment(): void
    {
        $supplier = Supplier::factory()->create();
        $store = $this->warehouse(['warehouse_type' => WarehouseType::RawMaterial]);
        $rice = $this->product(attributes: ['product_type' => ProductType::RawMaterial]);
        $this->actingWithPermissions([...self::MANAGE, 'purchasing.view', 'purchasing.create', 'purchasing.post', 'purchasing.payments.create']);
        $bank = $this->bankUlid();
        $grn = $this->postJson('/api/v1/purchasing/grns', ['supplier_id' => $supplier->ulid, 'warehouse_id' => $store->ulid, 'received_date' => '2026-12-05', 'items' => [['product_id' => $rice->ulid, 'quantity' => '10', 'unit_cost' => '100']]])->json('data.id');
        $this->postJson("/api/v1/purchasing/grns/{$grn}/post");
        $invoice = $this->postJson('/api/v1/purchasing/invoices', ['supplier_id' => $supplier->ulid, 'supplier_invoice_number' => 'S1', 'invoice_date' => '2026-12-06', 'items' => [['grn_id' => $grn, 'line_number' => 1, 'quantity' => '10']]])->json('data.id');
        $this->postJson("/api/v1/purchasing/invoices/{$invoice}/post");

        $pay = fn (string $number) => $this->postJson('/api/v1/purchasing/payments', [
            'supplier_id' => $supplier->ulid, 'payment_date' => '2026-12-08', 'payment_method_id' => 'CHEQUE', 'cash_bank_account_id' => $bank,
            'amount' => '1000.00', 'reference' => $number, 'auto_allocate' => true,
        ]);
        $first = $pay('900001')->assertCreated()->json('data.id');

        $cheque = $this->getJson('/api/v1/accounting/cheques?direction=issued')->assertOk()->assertJsonPath('data.0.status', 'issued')->assertJsonPath('data.0.supplier.id', $supplier->ulid)->json('data.0.id');
        $this->postJson("/api/v1/accounting/cheques/{$cheque}/cancel", ['reason' => 'Lost in post'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('reversed', DB::table('supplier_payments')->where('ulid', $first)->value('status'));
        $this->assertSame('1000.00', (string) DB::table('purchase_invoices')->where('ulid', $invoice)->value('balance_due'));

        $this->postJson('/api/v1/purchasing/payments', [
            'supplier_id' => $supplier->ulid, 'payment_date' => '2026-12-09', 'payment_method_id' => 'CHEQUE', 'cash_bank_account_id' => $bank,
            'amount' => '1000.00', 'reference' => '900002', 'auto_allocate' => true,
        ])->assertCreated();
        $second = DB::table('cheques')->where('cheque_number', '900002')->value('ulid');
        $this->postJson("/api/v1/accounting/cheques/{$second}/clear", ['cleared_on' => '2026-12-12'])->assertOk()->assertJsonPath('data.status', 'cleared');
        $this->postJson("/api/v1/accounting/cheques/{$second}/cancel", ['reason' => 'x'])->assertStatus(409);
        $this->assertAllJournalsBalanced();
    }

    public function test_viewing_does_not_allow_changing(): void
    {
        $receipt = $this->chequeReceipt();
        $this->actingWithPermissions(['accounting.cheques.view']);

        $this->getJson('/api/v1/accounting/cheques')->assertOk();
        $this->postJson('/api/v1/accounting/cheques/'.$this->chequeId($receipt).'/clear', ['cleared_on' => '2026-12-09'])->assertForbidden();
        $this->postJson('/api/v1/accounting/cheques/deposit', ['cheque_ids' => [$this->chequeId($receipt)], 'bank_account_id' => $this->bankUlid(), 'deposit_date' => '2026-12-07'])->assertForbidden();
    }
}
