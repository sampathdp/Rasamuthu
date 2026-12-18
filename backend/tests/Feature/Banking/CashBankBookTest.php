<?php

namespace Tests\Feature\Banking;

use App\Modules\Collections\Services\CustomerReceiptService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

/**
 * Cash book, bank book and daily cash summary are the ledger of the cash and bank accounts.
 */
class CashBankBookTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private int $bankId;

    private int $cashId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->bankId = $this->bankAccountId();
        $this->cashId = $this->cashAccountId();
        $service = app(CustomerReceiptService::class);
        $service->post($service->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer()->id,
            'receipt_date' => '2026-12-05',
            'payments' => [['payment_method_id' => $this->paymentMethodId('CASH'), 'cash_bank_account_id' => $this->cashId, 'amount' => '1000.00']],
        ]));
        $this->actingWithPermissions(['accounting.reports.view', 'accounting.deposits.view', 'accounting.deposits.manage']);
        $this->postJson('/api/v1/accounting/deposits', [
            'from_account_id' => $this->ulid($this->cashId),
            'bank_account_id' => $this->ulid($this->bankId),
            'deposit_date' => '2026-12-06',
            'amount' => '400.00',
        ])->assertCreated();
    }

    private function ulid(int $id): string
    {
        return (string) DB::table('cash_bank_accounts')->where('id', $id)->value('ulid');
    }

    public function test_the_cash_book_shows_receipts_payments_and_a_running_balance(): void
    {
        $response = $this->getJson('/api/v1/accounting/reports/cash-book?cash_bank_account_id='.$this->ulid($this->cashId).'&date_from=2026-12-06&date_to=2026-12-31')->assertOk();
        $response->assertJsonPath('data.book', 'cash')
            ->assertJsonPath('data.opening_balance', '1000.00')
            ->assertJsonPath('data.total_receipts', '0.00')
            ->assertJsonPath('data.total_payments', '400.00')
            ->assertJsonPath('data.closing_balance', '600.00')
            ->assertJsonPath('data.lines.0.payment', '400.00')
            ->assertJsonPath('data.lines.0.running_balance', '600.00');
    }

    public function test_the_bank_book_is_the_bank_ledger(): void
    {
        $this->getJson('/api/v1/accounting/reports/cash-book?cash_bank_account_id='.$this->ulid($this->bankId).'&date_from=2026-12-01&date_to=2026-12-31')->assertOk()
            ->assertJsonPath('data.book', 'bank')->assertJsonPath('data.total_receipts', '400.00')->assertJsonPath('data.closing_balance', '400.00');
    }

    public function test_the_daily_cash_summary_covers_every_account_for_the_day(): void
    {
        $day = $this->getJson('/api/v1/accounting/reports/daily-cash-summary?date=2026-12-06')->assertOk();
        $day->assertJsonPath('data.totals.opening_balance', '1000.00')
            ->assertJsonPath('data.totals.receipts', '400.00')
            ->assertJsonPath('data.totals.payments', '400.00')
            ->assertJsonPath('data.totals.closing_balance', '1000.00');
        $cash = collect($day->json('data.accounts'))->firstWhere('cash_bank_account.id', $this->ulid($this->cashId));
        $this->assertSame('600.00', $cash['closing_balance']);
        $this->assertNotEmpty($cash['by_source']);
    }

    public function test_the_reports_need_permission(): void
    {
        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/accounting/reports/daily-cash-summary?date=2026-12-06')->assertForbidden();
    }
}
