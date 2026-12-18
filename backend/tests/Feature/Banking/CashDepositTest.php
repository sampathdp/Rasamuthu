<?php

namespace Tests\Feature\Banking;

use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Customers\Models\Customer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * A cash deposit moves cash from a cash account to a bank account, keeps the bank's slip
 * photo, and can be reversed. It can never take more cash than the account holds.
 */
class CashDepositTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MANAGE = ['accounting.deposits.view', 'accounting.deposits.manage'];

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->customer = $this->customer();
        $service = app(CustomerReceiptService::class);
        $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-12-05',
            'payments' => [['payment_method_id' => $this->paymentMethodId('CASH'), 'cash_bank_account_id' => $this->cashAccountId(), 'amount' => '1000.00']],
        ]));
        Storage::fake('local');
    }

    private function ulid(int $accountId): string
    {
        return (string) DB::table('cash_bank_accounts')->where('id', $accountId)->value('ulid');
    }

    /** @return array<string, mixed> */
    private function body(array $over = []): array
    {
        return $over + [
            'from_account_id' => $this->ulid($this->cashAccountId()),
            'bank_account_id' => $this->ulid($this->bankAccountId()),
            'deposit_date' => '2026-12-08',
            'amount' => '600.00',
            'slip_number' => 'SL-1',
        ];
    }

    public function test_cash_moves_to_the_bank_and_the_slip_photo_is_kept(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $response = $this->post('/api/v1/accounting/deposits', $this->body(['slip_image' => UploadedFile::fake()->image('slip.jpg')]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.deposit_type', 'cash')
            ->assertJsonPath('data.amount', '600.00')
            ->assertJsonPath('data.slips.0.name', 'slip.jpg');

        $this->assertSame(400.0, (float) $this->ledgerBalance('1010'));
        $this->assertSame(600.0, (float) $this->ledgerBalance('1100'));
        $this->assertAllJournalsBalanced();

        $deposit = $response->json('data.id');
        $slip = $response->json('data.slips.0.id');
        Storage::disk('local')->assertExists((string) DB::table('attachments')->value('path'));
        $this->get("/api/v1/accounting/deposits/{$deposit}/slip/{$slip}")->assertOk();
    }

    public function test_a_deposit_cannot_exceed_the_cash_on_hand(): void
    {
        $this->actingWithPermissions(self::MANAGE);

        $this->postJson('/api/v1/accounting/deposits', $this->body(['amount' => '1000.01']))
            ->assertStatus(409)->assertJsonPath('error.code', 'DEPOSIT_EXCEEDS_CASH');
        $this->assertSame(0, DB::table('bank_deposits')->count());
    }

    public function test_a_slip_can_be_added_later_and_only_images_or_pdfs_are_accepted(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $id = $this->postJson('/api/v1/accounting/deposits', $this->body())->assertCreated()->json('data.id');

        $this->post("/api/v1/accounting/deposits/{$id}/slip", ['slip_image' => UploadedFile::fake()->create('slip.exe', 10)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/v1/accounting/deposits/{$id}/slip", ['slip_image' => UploadedFile::fake()->create('slip.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonCount(1, 'data.slips');
    }

    public function test_reversing_a_deposit_puts_the_cash_back(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $id = $this->postJson('/api/v1/accounting/deposits', $this->body())->assertCreated()->json('data.id');

        $this->postJson("/api/v1/accounting/deposits/{$id}/reverse", ['reason' => 'Wrong account'])
            ->assertOk()->assertJsonPath('data.status', 'reversed');

        $this->assertSame(1000.0, (float) $this->ledgerBalance('1010'));
        $this->assertSame(0.0, (float) $this->ledgerBalance('1100'));
        $this->assertAllJournalsBalanced();
        $this->postJson("/api/v1/accounting/deposits/{$id}/reverse", ['reason' => 'Again'])->assertStatus(409);
    }

    public function test_the_deposit_list_and_options_show_cash_on_hand(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $this->postJson('/api/v1/accounting/deposits', $this->body())->assertCreated();

        $this->getJson('/api/v1/accounting/deposits?deposit_type=cash')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slip_number', 'SL-1');
        $options = $this->getJson('/api/v1/accounting/deposits/options')->assertOk()->json('data');
        $cash = collect($options['cash_accounts'])->firstWhere('id', $this->ulid($this->cashAccountId()));
        $this->assertSame('400.00', $cash['balance']);
    }

    public function test_viewing_needs_permission(): void
    {
        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/accounting/deposits')->assertForbidden();
    }
}
