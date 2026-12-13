<?php

namespace Tests\Feature\Accounting;

use App\Modules\Collections\Services\CustomerReceiptService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Cash and bank account maintenance: each account gets its own ledger account, a sales
 * representative has at most one active float, and floats are cash accounts only.
 */
class CashBankAccountApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MANAGER = ['accounting.accounts.view', 'accounting.accounts.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function payload(array $attributes = []): array
    {
        return $attributes + [
            'code' => 'FLOAT-'.fake()->unique()->numerify('###'),
            'name' => 'Cash float',
            'account_kind' => 'cash',
            'branch_id' => $this->branch->ulid,
        ];
    }

    public function test_a_representative_float_gets_its_own_ledger_sub_account(): void
    {
        $this->actingWithPermissions(self::MANAGER);
        $first = $this->representative();
        $second = $this->representative();

        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['name' => 'Float - Rep A', 'sales_representative_id' => $first->ulid]))
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'float')
            ->assertJsonPath('data.gl_account.code', '1031')
            ->assertJsonPath('data.gl_account.name', 'Float - Rep A')
            ->assertJsonPath('data.sales_representative.id', $first->ulid)
            ->assertJsonPath('data.balance', '0.00');
        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['sales_representative_id' => $second->ulid]))
            ->assertCreated()
            ->assertJsonPath('data.gl_account.code', '1032');

        $parent = DB::table('accounts')->where('code', '1030')->first();
        $created = DB::table('accounts')->where('code', '1031')->first();
        $this->assertSame($parent->account_group_id, $created->account_group_id);
        $this->assertSame($parent->account_category_id, $created->account_category_id);
        $this->assertDatabaseHas('audit_logs', ['event' => 'cash_bank_account_created']);
    }

    public function test_a_representative_has_at_most_one_active_float(): void
    {
        $this->actingWithPermissions(self::MANAGER);
        $representative = $this->representative();

        $float = $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['sales_representative_id' => $representative->ulid]))
            ->assertCreated()->json('data.id');
        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['sales_representative_id' => $representative->ulid]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'REPRESENTATIVE_FLOAT_EXISTS');

        $this->postJson("/api/v1/accounting/cash-bank-accounts/{$float}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $replacement = $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['sales_representative_id' => $representative->ulid]))
            ->assertCreated()->json('data.id');

        $this->postJson("/api/v1/accounting/cash-bank-accounts/{$float}/activate")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'REPRESENTATIVE_FLOAT_EXISTS');
        $this->assertNotSame($float, $replacement);
    }

    public function test_an_existing_cash_account_can_be_linked_to_a_representative(): void
    {
        $this->actingWithPermissions(self::MANAGER);
        $representative = $this->representative();
        $account = $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['name' => 'Spare cash']))
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'cash')
            ->assertJsonPath('data.gl_account.code', '1011')
            ->json('data.id');

        $this->patchJson("/api/v1/accounting/cash-bank-accounts/{$account}", ['sales_representative_id' => $representative->ulid])
            ->assertOk()
            ->assertJsonPath('data.purpose', 'float')
            ->assertJsonPath('data.sales_representative.code', $representative->code);
        $this->assertDatabaseHas('audit_logs', ['event' => 'cash_bank_account_updated']);
    }

    public function test_only_cash_accounts_can_be_floats_and_banks_get_a_bank_ledger(): void
    {
        $this->actingWithPermissions(self::MANAGER);

        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['account_kind' => 'bank', 'sales_representative_id' => $this->representative()->ulid]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'FLOAT_MUST_BE_CASH');

        $bankId = DB::table('banks')->insertGetId(['code' => 'BOC', 'name' => 'Bank of Ceylon', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload([
            'code' => 'BOC-CUR', 'name' => 'BOC current account', 'account_kind' => 'bank', 'bank_id' => $bankId, 'account_number' => '0012345678',
        ]))->assertCreated()
            ->assertJsonPath('data.purpose', 'bank')
            ->assertJsonPath('data.bank.code', 'BOC')
            ->assertJsonPath('data.account_number', '0012345678')
            ->assertJsonPath('data.gl_account.code', '1101');
    }

    public function test_a_chosen_ledger_account_must_be_a_free_non_control_asset_account(): void
    {
        $this->actingWithPermissions(self::MANAGER);

        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['gl_account_id' => DB::table('accounts')->where('code', '1010')->value('ulid')]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'GL_ACCOUNT_ALREADY_LINKED');
        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['gl_account_id' => DB::table('accounts')->where('code', '1200')->value('ulid')]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'GL_ACCOUNT_NOT_ALLOWED');
        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['gl_account_id' => DB::table('accounts')->where('code', '4010')->value('ulid')]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'GL_ACCOUNT_NOT_ALLOWED');

        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['name' => 'Petty cash', 'gl_account_id' => DB::table('accounts')->where('code', '1020')->value('ulid')]))
            ->assertCreated()
            ->assertJsonPath('data.gl_account.code', '1020');
    }

    public function test_the_list_shows_each_accounts_ledger_balance_and_inactive_accounts(): void
    {
        $this->actingWithPermissions(self::MANAGER);
        $representative = $this->representative();
        $float = $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload(['code' => 'FLOAT-A', 'sales_representative_id' => $representative->ulid]))
            ->assertCreated()->json('data.id');

        $service = app(CustomerReceiptService::class);
        $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer(['is_credit_allowed' => true, 'credit_limit' => '50000.00', 'credit_days' => 30])->id,
            'receipt_date' => '2026-12-06',
            'sales_representative_id' => $representative->id,
            'payments' => [['payment_method_id' => $this->paymentMethodId(), 'cash_bank_account_id' => DB::table('cash_bank_accounts')->where('ulid', $float)->value('id'), 'amount' => '350.00']],
        ]));
        $this->postJson("/api/v1/accounting/cash-bank-accounts/{$float}/deactivate")->assertOk();

        $this->getJson('/api/v1/accounting/cash-bank-accounts?search=FLOAT-A')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.balance', '350.00')
            ->assertJsonPath('data.0.is_active', false);
        $this->getJson('/api/v1/accounting/cash-bank-accounts?is_active=1&account_kind=cash')
            ->assertOk()
            ->assertJsonMissing(['id' => $float]);
    }

    public function test_the_default_account_of_a_payment_method_cannot_be_deactivated(): void
    {
        $this->actingWithPermissions(self::MANAGER);
        DB::table('payment_methods')->where('code', 'CASH')->update(['default_cash_bank_account_id' => $this->cashAccountId()]);
        $ulid = DB::table('cash_bank_accounts')->where('id', $this->cashAccountId())->value('ulid');

        $this->postJson("/api/v1/accounting/cash-bank-accounts/{$ulid}/deactivate")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CASH_BANK_ACCOUNT_IN_USE');
    }

    public function test_the_form_options_list_representatives_with_their_float_and_the_next_codes(): void
    {
        $this->actingWithPermissions(self::MANAGER);
        $withFloat = $this->representative();
        $this->representativeCashAccountId($withFloat->id);

        $response = $this->getJson('/api/v1/accounting/cash-bank-accounts/options')->assertOk()
            ->assertJsonPath('data.next_gl_codes.cash', '1011')
            ->assertJsonPath('data.next_gl_codes.bank', '1101');
        $representative = collect($response->json('data.sales_representatives'))->firstWhere('id', $withFloat->ulid);
        $this->assertSame('FLOAT'.$withFloat->id, $representative['float_code']);
        $glCodes = collect($response->json('data.gl_accounts'))->pluck('code');
        $this->assertContains('1020', $glCodes);
        $this->assertNotContains('1010', $glCodes);
        $this->assertNotContains('1200', $glCodes);
    }

    public function test_viewers_cannot_change_accounts(): void
    {
        $this->actingWithPermissions(['accounting.accounts.view']);

        $this->getJson('/api/v1/accounting/cash-bank-accounts')->assertOk();
        $this->postJson('/api/v1/accounting/cash-bank-accounts', $this->payload())->assertForbidden();
        $this->getJson('/api/v1/accounting/cash-bank-accounts/options')->assertForbidden();
    }
}
