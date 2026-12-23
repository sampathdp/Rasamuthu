<?php

namespace Tests\Feature\Sales;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * The ERP receipt screens: list scope and filters, lookups, creation with public ids and
 * reversal restoring the invoice balance.
 */
class CustomerReceiptApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const OFFICE = ['collections.receipts.view', 'collections.receipts.view_all', 'collections.receipts.post', 'collections.receipts.reverse', 'sales.invoices.view', 'sales.invoices.view_all'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    private function postedCreditInvoice(Customer $customer, string $quantity = '5', array $overrides = []): SalesInvoice
    {
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '50', '60');

        return app(SalesInvoiceService::class)->post(
            $this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => $quantity]], 'credit', $overrides + ['invoice_date' => '2026-12-02'])
        );
    }

    private function creditCustomer(array $attributes = []): Customer
    {
        return $this->customer($attributes + ['is_credit_allowed' => true, 'credit_limit' => '50000.00', 'credit_days' => 30]);
    }

    private function receiptFor(Customer $customer, ?SalesRepresentative $representative, string $amount = '100.00'): CustomerReceipt
    {
        $service = app(CustomerReceiptService::class);

        return $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-06',
            'sales_representative_id' => $representative?->id,
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => $amount]],
        ]));
    }

    public function test_a_receipt_can_pay_the_old_outstanding_balance_and_the_invoice_together(): void
    {
        $customer = $this->creditCustomer();
        $invoice = $this->postedCreditInvoice($customer);
        app(CustomerOpeningBalanceService::class)->post($customer, '1000', '2026-12-01');
        $this->actingWithPermissions([...self::OFFICE, 'master_data.customers.view']);
        $account = DB::table('cash_bank_accounts')->where('id', $this->cashAccountId())->value('ulid');
        $pay = fn (array $extra) => $this->postJson('/api/v1/collections/receipts', $extra + [
            'branch_id' => $this->branch->ulid,
            'customer_id' => $customer->ulid,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => 'CASH', 'cash_bank_account_id' => $account, 'amount' => '1100.00']],
        ]);

        $pay(['opening_balance_amount' => '1500.00'])->assertStatus(422)->assertJsonPath('error.code', 'OPENING_BALANCE_EXCEEDED');

        $pay(['opening_balance_amount' => '600.00', 'allocations' => [['sales_invoice_id' => $invoice->ulid, 'amount' => '200.00']]])
            ->assertCreated()
            ->assertJsonPath('data.opening_balance_amount', '600.00')
            ->assertJsonPath('data.allocated_amount', '200.00')
            ->assertJsonPath('data.unallocated_amount', '300.00');

        $this->getJson("/api/v1/master-data/customers/{$customer->ulid}/transactions")->assertOk()
            ->assertJsonPath('data.opening_balance.amount', '1000.00')
            ->assertJsonPath('data.opening_balance.paid', '600.00')
            ->assertJsonPath('data.opening_balance.outstanding', '400.00');

        $pay(['auto_allocate' => true, 'payments' => [['payment_method_id' => 'CASH', 'cash_bank_account_id' => $account, 'amount' => '400.00']]])
            ->assertCreated()->assertJsonPath('data.opening_balance_amount', '400.00');
        $this->getJson("/api/v1/master-data/customers/{$customer->ulid}/transactions")
            ->assertJsonPath('data.opening_balance.outstanding', '0.00');
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_the_customer_statement_lists_every_transaction_with_a_running_balance(): void
    {
        $customer = $this->creditCustomer();
        app(CustomerOpeningBalanceService::class)->post($customer, '1000', '2026-12-01');
        $invoice = $this->postedCreditInvoice($customer);
        $this->receiptFor($customer, null);
        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all']);
        $url = "/api/v1/master-data/customers/{$customer->ulid}/statement";

        $this->getJson($url)->assertOk()
            ->assertJsonCount(3, 'data.entries')
            ->assertJsonPath('data.date_from', '2026-12-01')
            ->assertJsonPath('data.opening_balance', '0.00')
            ->assertJsonPath('data.entries.1.document_number', $invoice->invoice_number)
            ->assertJsonPath('data.closing_balance', '1400.00');

        $this->getJson("{$url}?date_from=2026-12-02&date_to=2026-12-05")->assertOk()
            ->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.opening_balance', '1000.00')
            ->assertJsonPath('data.closing_balance', '1500.00');
    }

    public function test_a_receipt_created_with_public_ids_reduces_the_invoice_balance_and_reversal_restores_it(): void
    {
        $customer = $this->creditCustomer();
        $invoice = $this->postedCreditInvoice($customer);
        $this->actingWithPermissions(self::OFFICE);
        $account = DB::table('cash_bank_accounts')->where('id', $this->cashAccountId())->value('ulid');

        $receipt = $this->postJson('/api/v1/collections/receipts', [
            'branch_id' => $this->branch->ulid,
            'customer_id' => $customer->ulid,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => 'CASH', 'cash_bank_account_id' => $account, 'amount' => '200.00']],
            'allocations' => [['sales_invoice_id' => $invoice->ulid, 'amount' => '200.00']],
        ])->assertCreated()
            ->assertJsonPath('data.total_amount', '200.00')
            ->assertJsonPath('data.allocated_amount', '200.00')
            ->assertJsonPath('data.payments.0.payment_method.id', 'CASH')
            ->assertJsonPath('data.payments.0.cash_bank_account.id', $account)
            ->assertJsonPath('data.allocations.0.sales_invoice_id', $invoice->ulid);

        $this->assertSame('300.00', (string) $invoice->fresh()->balance_due);

        $this->postJson('/api/v1/collections/receipts/'.$receipt->json('data.id').'/reverse', ['reason' => 'Entered twice'])
            ->assertOk()
            ->assertJsonPath('data.status', 'reversed')
            ->assertJsonPath('data.reversal_reason', 'Entered twice');

        $this->assertSame('500.00', (string) $invoice->fresh()->balance_due);
        $this->assertAllJournalsBalanced();
        $this->assertReceivablesSubledgerMatchesControlAccount();
    }

    public function test_payment_methods_that_need_a_reference_reject_a_payment_without_one(): void
    {
        $customer = $this->creditCustomer();
        $this->actingWithPermissions(self::OFFICE);

        $this->postJson('/api/v1/collections/receipts', [
            'branch_id' => $this->branch->ulid,
            'customer_id' => $customer->ulid,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => 'BANK_TRANSFER', 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '100.00']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['payments.0.reference'], 'error.details');

        $this->assertSame(0, CustomerReceipt::query()->count());
    }

    public function test_an_inactive_cash_account_cannot_take_new_receipts(): void
    {
        $customer = $this->creditCustomer();
        DB::table('cash_bank_accounts')->where('id', $this->cashAccountId())->update(['is_active' => false]);
        $this->actingWithPermissions(self::OFFICE);

        $this->postJson('/api/v1/collections/receipts', [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => 'CASH', 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '100.00']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['payments.0.cash_bank_account_id'], 'error.details');
    }

    public function test_the_receipt_list_is_limited_to_the_representatives_own_receipts(): void
    {
        $user = $this->representativeUser(['collections.receipts.view']);
        $own = SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail();
        $customer = $this->creditCustomer();
        $mine = $this->receiptFor($customer, $own);
        $this->receiptFor($customer, $this->representative());
        $this->receiptFor($customer, null);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/collections/receipts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->ulid)
            ->assertJsonPath('data.0.sales_representative.id', $own->ulid);

        $this->actingWithPermissions(['collections.receipts.view', 'collections.receipts.view_all']);
        $this->getJson('/api/v1/collections/receipts')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 3);
    }

    public function test_the_receipt_list_filters_by_customer_status_and_search(): void
    {
        $first = $this->creditCustomer(['name' => 'Kumara Stores']);
        $second = $this->creditCustomer(['name' => 'Lanka Traders']);
        $kept = $this->receiptFor($first, null);
        $reversed = $this->receiptFor($second, null);
        app(CustomerReceiptService::class)->reverse($reversed, 'Test');
        $this->actingWithPermissions(['collections.receipts.view', 'collections.receipts.view_all']);

        $this->getJson("/api/v1/collections/receipts?customer_id={$first->ulid}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $kept->ulid);
        $this->getJson('/api/v1/collections/receipts?status=reversed')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $reversed->ulid);
        $this->getJson('/api/v1/collections/receipts?search=Lanka')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $reversed->ulid);
        $this->getJson('/api/v1/collections/receipts?search='.$kept->receipt_number)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_receipt_list_finds_the_receipt_that_paid_a_cash_sale_by_its_invoice(): void
    {
        $customer = $this->creditCustomer();
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '50', '60');
        $this->cashAccountId();
        $cashSale = app(SalesInvoiceService::class)->post(
            $this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '2']], 'cash', ['invoice_date' => '2026-12-02'])
        );
        $this->receiptFor($customer, null);
        $this->actingWithPermissions(['collections.receipts.view', 'collections.receipts.view_all']);

        $receiptId = CustomerReceipt::query()->where('cash_sale_invoice_id', $cashSale->id)->value('ulid');
        $this->assertNotNull($receiptId);
        $this->getJson("/api/v1/collections/receipts?sales_invoice_id={$cashSale->ulid}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $receiptId)
            ->assertJsonPath('data.0.total_amount', '200.00');
    }

    public function test_a_representative_records_web_receipts_only_for_themselves_and_their_customers(): void
    {
        $user = $this->representativeUser(['collections.receipts.view', 'collections.receipts.post']);
        $own = SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail();
        $other = $this->representative();
        Sanctum::actingAs($user);
        $float = $this->representativeCashAccountId($own->id);
        $payload = fn (Customer $customer, array $extra = []): array => $extra + [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => 'CASH', 'cash_bank_account_id' => $float, 'amount' => '50.00']],
        ];

        $this->postJson('/api/v1/collections/receipts', $payload($this->creditCustomer(['default_sales_representative_id' => $other->id])))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CUSTOMER_NOT_ASSIGNED');

        $ownCustomer = $this->creditCustomer(['default_sales_representative_id' => $own->id]);
        $this->postJson('/api/v1/collections/receipts', $payload($ownCustomer, ['sales_representative_id' => $other->id]))->assertForbidden();
        $this->postJson('/api/v1/collections/receipts', $payload($ownCustomer))
            ->assertCreated()
            ->assertJsonPath('data.sales_representative.id', $own->ulid);
    }

    public function test_lookups_list_active_payment_methods_and_cash_accounts(): void
    {
        $this->cashAccountId();
        $this->actingWithPermissions(['collections.receipts.view']);

        $methods = collect($this->getJson('/api/v1/collections/payment-methods')->assertOk()->json('data'));
        $this->assertSame(false, $methods->firstWhere('id', 'CASH')['requires_reference']);
        $this->assertSame(true, $methods->firstWhere('id', 'CHEQUE')['requires_reference']);

        $accounts = collect($this->getJson('/api/v1/collections/cash-bank-accounts')->assertOk()->json('data'));
        $this->assertNotNull($accounts->firstWhere('code', 'CB1010'));
        $this->assertSame($this->branch->ulid, $accounts->firstWhere('code', 'CB1010')['branch_id']);
    }

    public function test_a_representative_collects_cash_and_cheques_only_into_their_own_float_and_transfers_only_into_a_bank(): void
    {
        $user = $this->representativeUser(['collections.receipts.view', 'collections.receipts.post']);
        $own = SalesRepresentative::query()->where('user_id', $user->id)->firstOrFail();
        $customer = $this->creditCustomer(['default_sales_representative_id' => $own->id]);
        $float = $this->representativeCashAccountId($own->id);
        $otherFloat = $this->representativeCashAccountId($this->representative()->id, '1020');
        $bank = $this->bankAccountId();
        Sanctum::actingAs($user);
        $receipt = fn (string $method, int $account, ?string $reference = null): array => [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => $method, 'cash_bank_account_id' => $account, 'amount' => '40.00', 'reference' => $reference]],
        ];

        foreach ([['CASH', $this->cashAccountId()], ['CASH', $otherFloat], ['CHEQUE', $bank], ['BANK_TRANSFER', $float]] as [$method, $account]) {
            $this->postJson('/api/v1/collections/receipts', $receipt($method, $account, 'REF-1'))
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'COLLECTION_ACCOUNT_NOT_ALLOWED');
        }
        $this->assertSame(0, CustomerReceipt::query()->count());

        $this->postJson('/api/v1/collections/receipts', $receipt('CASH', $float))->assertCreated();
        $this->postJson('/api/v1/collections/receipts', $receipt('CHEQUE', $float, 'CHQ 000123 BOC'))->assertCreated();
        $this->postJson('/api/v1/collections/receipts', $receipt('BANK_TRANSFER', $bank, 'TRF-889'))->assertCreated();
    }

    public function test_office_users_may_collect_into_any_active_account(): void
    {
        $customer = $this->creditCustomer();
        $float = $this->representativeCashAccountId($this->representative()->id);
        $this->actingWithPermissions(self::OFFICE);

        $this->postJson('/api/v1/collections/receipts', [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'receipt_date' => '2026-12-06',
            'payments' => [['payment_method_id' => 'CASH', 'cash_bank_account_id' => $float, 'amount' => '40.00']],
        ])->assertCreated();
    }
}
