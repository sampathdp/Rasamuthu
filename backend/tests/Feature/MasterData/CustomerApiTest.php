<?php

namespace Tests\Feature\MasterData;

use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Sales\Services\SalesInvoiceService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class CustomerApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MANAGE = ['master_data.customers.view', 'master_data.customers.view_all', 'master_data.customers.create', 'master_data.customers.update'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_customer_is_created_with_contacts_addresses_and_no_assumed_credit_terms(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $representative = $this->representative();

        $id = $this->postJson('/api/v1/master-data/customers', [
            'code' => 'C-0001',
            'name' => 'Lakmal Stores',
            'branch_id' => $this->branch->ulid,
            'sales_representative_id' => $representative->ulid,
            'price_list_id' => $this->publicId('price_lists', 'RETAIL'),
            'vat_registration_number' => '123456789-7000',
            'credit_limit' => '50000.00',
            'is_credit_allowed' => true,
            'contacts' => [['name' => 'Lakmal', 'mobile' => '0771234567', 'is_primary' => true]],
            'addresses' => [
                ['address_type' => 'billing', 'line1' => '12 Main Street', 'city' => 'Wellawaya', 'is_default' => true],
                ['address_type' => 'delivery', 'line1' => 'Shop 4, Market Road', 'city' => 'Wellawaya'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.branch.code', 'HO')
            ->assertJsonPath('data.sales_representative.id', $representative->ulid)
            ->assertJsonPath('data.price_list.code', 'RETAIL')
            ->assertJsonPath('data.credit.is_credit_allowed', false)
            ->assertJsonPath('data.credit.credit_limit', '0.00')
            ->assertJsonPath('data.credit.credit_days', 0)
            ->assertJsonCount(1, 'data.contacts')
            ->assertJsonCount(2, 'data.addresses')
            ->assertJsonPath('data.addresses.1.address_type', 'delivery')
            ->json('data.id');

        $customer = Customer::query()->where('ulid', $id)->firstOrFail();
        $this->assertAudited('customer_created', $customer->id);
    }

    public function test_opening_balance_is_accepted_once_when_editing_is_switched_off(): void
    {
        config(['erp.customer_opening_balance_editable' => false]);
        $this->actingWithPermissions([...self::MANAGE, 'master_data.customers.manage_opening_balance']);
        $customer = $this->customer();
        $url = "/api/v1/master-data/customers/{$customer->ulid}";

        $this->getJson("{$url}/transactions")->assertOk()->assertJsonPath('data.opening_balance', null);
        $this->postJson("{$url}/opening-balance", ['amount' => '-670.00', 'date' => '2026-12-14'])
            ->assertCreated()->assertJsonPath('data.type', 'credit');
        $this->postJson("{$url}/opening-balance", ['amount' => '100.00', 'date' => '2026-12-14'])->assertStatus(409);
        $this->getJson("{$url}/transactions")->assertOk()
            ->assertJsonPath('data.opening_balance.amount', '-670.00')
            ->assertJsonPath('data.opening_balance.date', '2026-12-14')
            ->assertJsonPath('data.opening_balance.editable', false)
            ->assertJsonPath('data.outstanding_balance', '-670.00');
    }

    public function test_opening_balance_can_be_corrected_once_while_editing_is_allowed(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'master_data.customers.manage_opening_balance']);
        $customer = $this->customer();
        $url = "/api/v1/master-data/customers/{$customer->ulid}";

        foreach (['-670.00', '100.00', '100.00'] as $amount) {
            $this->postJson("{$url}/opening-balance", ['amount' => $amount, 'date' => '2026-12-14'])->assertCreated();
        }
        $this->postJson("{$url}/opening-balance", ['amount' => '250.50', 'date' => '2026-12-14'])
            ->assertStatus(409)->assertJsonPath('error.code', 'OPENING_BALANCE_ALREADY_CORRECTED');

        $this->getJson("{$url}/transactions")->assertOk()
            ->assertJsonPath('data.opening_balance.amount', '100.00')
            ->assertJsonPath('data.opening_balance.outstanding', '100.00')
            ->assertJsonPath('data.opening_balance.editable', false)
            ->assertJsonPath('data.outstanding_balance', '100.00');
        $this->assertSame(2, DB::table('customer_ledger_entries')->where('customer_id', $customer->id)->count());
        $this->assertReceivablesSubledgerMatchesControlAccount();
        $this->assertAllJournalsBalanced();
    }

    public function test_opening_balance_needs_its_own_permission(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $customer = $this->customer();

        $this->postJson("/api/v1/master-data/customers/{$customer->ulid}/opening-balance", ['amount' => '100.00'])->assertForbidden();
    }

    public function test_empty_code_is_assigned_from_the_sequence_and_skips_codes_entered_by_hand(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $this->customer(['code' => 'CUS-00002']);

        $codes = [];
        foreach (['', null, ''] as $code) {
            $codes[] = $this->postJson('/api/v1/master-data/customers', ['code' => $code, 'name' => 'Auto', 'branch_id' => $this->branch->ulid])
                ->assertCreated()->json('data.code');
        }
        $this->postJson('/api/v1/master-data/customers', ['name' => 'No code key', 'branch_id' => $this->branch->ulid])
            ->assertCreated()->assertJsonPath('data.code', 'CUS-00005');

        $this->assertSame(['CUS-00001', 'CUS-00003', 'CUS-00004'], $codes);
    }

    public function test_validation_rejects_duplicates_bad_references_and_bad_children(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $existing = $this->customer(['code' => 'C-DUP']);

        $this->postJson('/api/v1/master-data/customers', [
            'code' => $existing->code, 'name' => 'X', 'branch_id' => (string) $this->branch->id,
            'email' => 'not-an-email', 'addresses' => [['address_type' => 'shipping', 'line1' => '']],
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'branch_id', 'email', 'addresses.0.address_type', 'addresses.0.line1'], 'error.details');

        $this->postJson('/api/v1/master-data/customers', [
            'code' => 'C-2', 'name' => 'X', 'branch_id' => $this->branch->ulid,
            'addresses' => [
                ['address_type' => 'billing', 'line1' => 'a', 'is_default' => true],
                ['address_type' => 'billing', 'line1' => 'b', 'is_default' => true],
            ],
        ])->assertStatus(422)->assertJsonPath('error.code', 'DEFAULT_ADDRESS_DUPLICATED');
        $this->assertDatabaseMissing('customers', ['code' => 'C-2']);
    }

    public function test_credit_terms_need_their_own_permission_and_explicit_values(): void
    {
        $customer = $this->customer();
        $this->actingWithPermissions(self::MANAGE);
        $this->putJson("/api/v1/master-data/customers/{$customer->ulid}/credit", ['is_credit_allowed' => true, 'credit_limit' => '1000', 'credit_days' => 30])
            ->assertForbidden();

        $this->actingWithPermissions([...self::MANAGE, 'master_data.customers.manage_credit']);
        $url = "/api/v1/master-data/customers/{$customer->ulid}/credit";

        $this->putJson($url, ['is_credit_allowed' => true])->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit', 'credit_days'], 'error.details');
        $this->putJson($url, ['is_credit_allowed' => true, 'credit_limit' => '-1', 'credit_days' => 30])->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit'], 'error.details');
        $this->putJson($url, ['is_credit_allowed' => false, 'payment_term_id' => $this->publicId('payment_terms', 'CR30')])->assertStatus(422)
            ->assertJsonPath('error.code', 'PAYMENT_TERM_REQUIRES_CREDIT');

        $this->putJson($url, ['is_credit_allowed' => true, 'credit_limit' => '250000.50', 'credit_days' => 30, 'payment_term_id' => $this->publicId('payment_terms', 'CR30')])
            ->assertOk()
            ->assertJsonPath('data.credit.credit_limit', '250000.50')
            ->assertJsonPath('data.credit.payment_term.code', 'CR30');

        $audit = $this->assertAudited('customer_credit_changed', $customer->id);
        $this->assertSame('0.00', json_decode($audit->old_values, true)['credit_limit']);
        $this->assertSame('250000.50', json_decode($audit->new_values, true)['credit_limit']);
    }

    public function test_customer_changes_do_not_modify_historical_invoices(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'master_data.customers.manage_credit']);
        $customer = $this->customer(['is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 14]);
        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '40.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($customer, $warehouse, [['product' => $product, 'quantity' => '2']]));
        $before = DB::table('sales_invoices')->where('id', $invoice->id)->first();

        $this->patchJson("/api/v1/master-data/customers/{$customer->ulid}", ['name' => 'Renamed', 'sales_route_id' => null])->assertOk();
        $this->putJson("/api/v1/master-data/customers/{$customer->ulid}/credit", ['is_credit_allowed' => true, 'credit_limit' => '5', 'credit_days' => 60])->assertOk();
        $this->postJson("/api/v1/master-data/customers/{$customer->ulid}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');

        $this->assertEquals($before, DB::table('sales_invoices')->where('id', $invoice->id)->first());

        $this->getJson("/api/v1/master-data/customers/{$customer->ulid}/transactions")
            ->assertOk()
            ->assertJsonPath('data.invoice_count', 1)
            ->assertJsonPath('data.open_invoice_count', 1)
            ->assertJsonPath('data.outstanding_balance', (string) $before->grand_total)
            ->assertJsonPath('data.last_invoice.id', $invoice->ulid)
            ->assertJsonPath('data.last_receipt', null);
    }

    public function test_representatives_only_reach_their_own_customers(): void
    {
        $ownUser = $this->representativeUser(['master_data.customers.view', 'master_data.customers.create', 'master_data.customers.update']);
        $own = DB::table('sales_representatives')->where('user_id', $ownUser->id)->value('id');
        $other = $this->representative();
        $mine = $this->customer(['default_sales_representative_id' => $own, 'name' => 'Mine']);
        $theirs = $this->customer(['default_sales_representative_id' => $other->id, 'name' => 'Theirs']);
        Sanctum::actingAs($ownUser);

        $this->getJson('/api/v1/master-data/customers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->ulid);
        $this->getJson("/api/v1/master-data/customers?sales_representative_id={$other->ulid}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/master-data/customers/{$theirs->ulid}")->assertNotFound();
        $this->getJson("/api/v1/master-data/customers/{$theirs->ulid}/transactions")->assertNotFound();
        $this->patchJson("/api/v1/master-data/customers/{$theirs->ulid}", ['name' => 'Hijacked'])->assertNotFound();
        $this->patchJson("/api/v1/master-data/customers/{$mine->ulid}", ['sales_representative_id' => $other->ulid])->assertForbidden();

        $created = $this->postJson('/api/v1/master-data/customers', ['name' => 'New', 'branch_id' => $this->branch->ulid])
            ->assertCreated()->json('data.id');
        $this->assertSame((int) $own, (int) Customer::query()->where('ulid', $created)->value('default_sales_representative_id'));
        $this->postJson('/api/v1/master-data/customers', ['code' => 'C-NEW2', 'name' => 'New', 'branch_id' => $this->branch->ulid, 'sales_representative_id' => $other->ulid])
            ->assertForbidden();

        $this->assertSame('Theirs', Customer::query()->findOrFail($theirs->id)->name);
    }

    public function test_outstanding_summary_includes_opening_balances_and_deducts_receipts(): void
    {
        $ownUser = $this->representativeUser(['master_data.customers.view']);
        $own = DB::table('sales_representatives')->where('user_id', $ownUser->id)->value('id');
        $mine = $this->customer(['default_sales_representative_id' => $own, 'is_credit_allowed' => true, 'credit_limit' => '100000.00', 'credit_days' => 14]);
        $second = $this->customer(['default_sales_representative_id' => $own]);
        $theirs = $this->customer(['default_sales_representative_id' => $this->representative()->id]);

        $openings = app(CustomerOpeningBalanceService::class);
        $openings->post($mine, '1000', '2026-12-14');
        $openings->post($second, '-50', '2026-12-14');
        $openings->post($theirs, '5000', '2026-12-14');

        $product = $this->product('100.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '40.00');
        $invoice = app(SalesInvoiceService::class)->post($this->draftInvoice($mine, $warehouse, [['product' => $product, 'quantity' => '2']]));

        $receipts = app(CustomerReceiptService::class);
        $receipts->autoAllocate($receipts->post($receipts->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $mine->id,
            'receipt_date' => '2026-12-15',
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '400']],
        ])));

        Sanctum::actingAs($ownUser);
        $this->getJson('/api/v1/master-data/customers/outstanding-summary')->assertOk()
            ->assertJsonPath('data.outstanding_balance', bcadd('550.00', (string) $invoice->grand_total, 2))
            ->assertJsonPath('data.customer_count', 1);

        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all']);
        $this->getJson('/api/v1/master-data/customers/outstanding-summary')->assertOk()
            ->assertJsonPath('data.outstanding_balance', bcadd('5550.00', (string) $invoice->grand_total, 2))
            ->assertJsonPath('data.customer_count', 2);

        $this->actingWithPermissions(['master_data.customers.view']);
        $this->getJson('/api/v1/master-data/customers/outstanding-summary')->assertOk()
            ->assertJsonPath('data.outstanding_balance', '0.00')
            ->assertJsonPath('data.customer_count', 0);
    }

    public function test_user_without_a_representative_and_without_view_all_sees_no_customers(): void
    {
        $this->customer();
        $this->actingWithPermissions(['master_data.customers.view']);

        $this->getJson('/api/v1/master-data/customers')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_list_filters_and_search(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $route = $this->salesRouteId('R01');
        $this->customer(['name' => 'Saman Traders', 'sales_route_id' => $route]);
        $this->customer(['name' => 'Kamal Stores', 'status' => 'inactive']);
        $this->customer(['name' => 'Saman Bakers', 'is_credit_allowed' => true]);

        $this->getJson('/api/v1/master-data/customers?search=saman&sort=name')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.name', 'Saman Bakers');
        $this->getJson('/api/v1/master-data/customers?status=inactive')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/master-data/customers?is_credit_allowed=true')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/master-data/customers?sales_route_id='.$this->publicId('sales_routes', 'R01'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/master-data/customers?sort=credit_limit')->assertStatus(422);
    }

    public function test_contacts_are_replaced_and_audited(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $customer = $this->customer();
        $customer->contacts()->create(['name' => 'Old contact']);

        $this->patchJson("/api/v1/master-data/customers/{$customer->ulid}", ['contacts' => [['name' => 'New contact', 'is_primary' => true]]])
            ->assertOk()->assertJsonCount(1, 'data.contacts')->assertJsonPath('data.contacts.0.name', 'New contact');

        $audit = $this->assertAudited('customer_contacts_changed', $customer->id);
        $this->assertSame('Old contact', json_decode($audit->old_values, true)['contacts'][0]['name']);
    }
}
