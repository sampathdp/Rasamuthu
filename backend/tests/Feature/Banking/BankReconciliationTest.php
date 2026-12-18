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
 * A reconciliation completes only when the bank statement agrees with the ticked ledger lines.
 */
class BankReconciliationTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private const MANAGE = ['accounting.reconciliation.view', 'accounting.reconciliation.manage', 'accounting.deposits.view', 'accounting.deposits.manage'];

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
        $this->actingWithPermissions(self::MANAGE);
    }

    private function ulid(string $table, string $column, mixed $value): string
    {
        return (string) DB::table($table)->where($column, $value)->value('ulid');
    }

    private function deposit(string $amount, string $date): void
    {
        $this->postJson('/api/v1/accounting/deposits', [
            'from_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->cashId),
            'bank_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->bankId),
            'deposit_date' => $date,
            'amount' => $amount,
        ])->assertCreated();
    }

    /** @return array<string, mixed> */
    private function start(string $closing, string $date = '2026-12-10', ?string $opening = '0'): array
    {
        return $this->postJson('/api/v1/accounting/reconciliations', [
            'bank_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->bankId),
            'statement_date' => $date,
            'statement_closing_balance' => $closing,
            'statement_opening_balance' => $opening,
        ])->assertCreated()->json('data');
    }

    /** @return list<int> */
    private function lineIds(array $reconciliation): array
    {
        return array_column($reconciliation['lines'], 'id');
    }

    public function test_it_completes_when_the_statement_matches_the_ticked_lines(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $this->deposit('200.00', '2026-12-09');
        $rec = $this->start('800.00');
        $this->assertCount(2, $rec['lines']);
        $this->assertSame('800.00', $rec['difference'], 'Nothing ticked yet.');

        $ticked = $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => $this->lineIds($rec)])->assertOk();
        $ticked->assertJsonPath('data.difference', '0.00')->assertJsonPath('data.book_balance', '800.00')->assertJsonPath('data.ticked_count', 2);

        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_it_will_not_complete_while_the_statement_and_the_ledger_differ(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $rec = $this->start('650.00');
        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => $this->lineIds($rec)])->assertJsonPath('data.difference', '50.00');

        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertStatus(409)->assertJsonPath('error.code', 'RECONCILIATION_DIFFERENCE');
    }

    public function test_a_bank_charge_the_books_missed_can_be_recorded_and_ticked(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $this->postJson('/api/v1/accounting/bank-transactions', [
            'bank_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->bankId),
            'transaction_type' => 'charge',
            'transaction_date' => '2026-12-09',
            'amount' => '25.00',
            'counter_account_id' => $this->ulid('accounts', 'code', '6600'),
            'description' => 'Monthly fee',
        ])->assertCreated()->assertJsonPath('data.amount', '25.00');
        $this->assertSame(575.0, (float) $this->ledgerBalance('1100'));
        $this->assertAllJournalsBalanced();

        $rec = $this->start('575.00');
        $this->assertCount(2, $rec['lines']);
        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => $this->lineIds($rec)])->assertJsonPath('data.difference', '0.00');
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk();
    }

    public function test_a_reconciled_line_is_not_offered_again_and_the_next_one_opens_at_the_last_closing(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $first = $this->start('600.00');
        $this->putJson("/api/v1/accounting/reconciliations/{$first['id']}/lines", ['line_ids' => $this->lineIds($first)]);
        $this->postJson("/api/v1/accounting/reconciliations/{$first['id']}/complete")->assertOk();

        $this->deposit('100.00', '2026-12-12');
        $second = $this->start('700.00', '2026-12-14', '999');
        $this->assertSame('600.00', $second['statement_opening_balance'], 'Opening follows the previous statement.');
        $this->assertCount(1, $second['lines']);

        $this->putJson("/api/v1/accounting/reconciliations/{$second['id']}/lines", ['line_ids' => $this->lineIds($first)])
            ->assertStatus(422)->assertJsonPath('error.code', 'RECONCILIATION_LINE_INVALID');
    }

    public function test_only_one_open_reconciliation_per_account_and_dates_must_move_forward(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $rec = $this->start('600.00');
        $this->postJson('/api/v1/accounting/reconciliations', [
            'bank_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->bankId), 'statement_date' => '2026-12-11', 'statement_closing_balance' => '1',
        ])->assertStatus(409)->assertJsonPath('error.code', 'RECONCILIATION_IN_PROGRESS');

        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => $this->lineIds($rec)]);
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk();
        $this->postJson('/api/v1/accounting/reconciliations', [
            'bank_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->bankId), 'statement_date' => '2026-12-10', 'statement_closing_balance' => '1',
        ])->assertStatus(422)->assertJsonPath('error.code', 'RECONCILIATION_DATE_INVALID');
    }

    public function test_a_completed_reconciliation_can_be_reopened_then_discarded(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $rec = $this->start('600.00');
        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => $this->lineIds($rec)]);
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk();

        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => []])->assertStatus(409);
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/reopen", ['reason' => 'Wrong balance'])->assertOk()->assertJsonPath('data.status', 'draft');
        $this->deleteJson("/api/v1/accounting/reconciliations/{$rec['id']}")->assertOk();
        $this->assertSame(0, DB::table('bank_reconciliation_lines')->count());
    }

    public function test_it_needs_permission(): void
    {
        $this->actingWithPermissions(['accounting.reconciliation.view']);
        $this->postJson('/api/v1/accounting/reconciliations', [])->assertForbidden();
        $this->actingWithPermissions([]);
        $this->getJson('/api/v1/accounting/reconciliations')->assertForbidden();
    }

    private function statement(array $rec, array $lines)
    {
        return $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/statement", ['lines' => $lines]);
    }

    private function charge(string $amount, string $date): string
    {
        return (string) $this->postJson('/api/v1/accounting/bank-transactions', [
            'bank_account_id' => $this->ulid('cash_bank_accounts', 'id', $this->bankId),
            'transaction_type' => 'charge',
            'transaction_date' => $date,
            'amount' => $amount,
            'counter_account_id' => $this->ulid('accounts', 'code', '6600'),
        ])->assertCreated()->json('data.id');
    }

    public function test_an_imported_statement_is_matched_and_blocks_completion_until_every_line_is_matched(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $rec = $this->start('575.00');

        $imported = $this->statement($rec, [
            ['date' => '2026-12-08', 'amount' => '600.00', 'description' => 'Cash deposit'],
            ['date' => '2026-12-09', 'amount' => '-25.00', 'description' => 'Monthly fee'],
        ])->assertOk();
        $imported->assertJsonPath('data.import.matched', 1)->assertJsonPath('data.unmatched_statement_count', 1)->assertJsonPath('data.difference', '-25.00');
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertStatus(409)->assertJsonPath('error.code', 'RECONCILIATION_UNMATCHED_STATEMENT');

        $this->charge('25.00', '2026-12-09');
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/auto-match")->assertOk()
            ->assertJsonPath('data.import.matched', 1)->assertJsonPath('data.unmatched_statement_count', 0)->assertJsonPath('data.difference', '0.00');
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk();
    }

    public function test_a_statement_line_can_be_matched_by_hand_and_unmatched(): void
    {
        $this->deposit('600.00', '2026-12-06');
        $rec = $this->start('600.00');
        $line = $this->lineIds($rec)[0];
        $shown = $this->statement($rec, [['date' => '2026-12-17', 'amount' => '600.00']])->assertOk();
        $shown->assertJsonPath('data.unmatched_statement_count', 1);
        $statementId = $shown->json('data.statement_lines.0.id');

        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/statement-lines/{$statementId}", ['journal_entry_line_id' => $line])
            ->assertOk()->assertJsonPath('data.unmatched_statement_count', 0)->assertJsonPath('data.difference', '0.00');
        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/statement-lines/{$statementId}", ['journal_entry_line_id' => null])
            ->assertOk()->assertJsonPath('data.unmatched_statement_count', 1)->assertJsonPath('data.difference', '600.00');
    }

    public function test_a_reversed_entry_and_its_reversal_are_ticked_together(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $this->deposit('200.00', '2026-12-08');
        $depositId = DB::table('bank_deposits')->where('total_amount', '600.00')->value('ulid');
        $this->postJson("/api/v1/accounting/deposits/{$depositId}/reverse", ['reason' => 'Entered twice'])->assertOk();

        $rec = $this->start('200.00');
        $this->assertCount(3, $rec['lines']);
        $original = collect($rec['lines'])->first(fn ($l): bool => $l['debit'] === '600.00');
        $this->assertNotNull($original['pair_line_id']);

        $ticked = $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => [$original['id']]])->assertOk();
        $this->assertSame(2, $ticked->json('data.ticked_count'), 'Ticking one of the pair ticks the other.');

        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => []])->assertOk()->assertJsonPath('data.ticked_count', 0);
        $matched = $this->statement($rec, [['date' => '2026-12-08', 'amount' => '200.00']])->assertOk();
        $matched->assertJsonPath('data.ticked_count', 3)->assertJsonPath('data.difference', '0.00');
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk();
    }

    public function test_a_bank_charge_can_be_reversed_until_it_is_reconciled(): void
    {
        $this->deposit('600.00', '2026-12-08');
        $charge = $this->charge('25.00', '2026-12-09');
        $this->assertSame(575.0, (float) $this->ledgerBalance('1100'));

        $this->postJson("/api/v1/accounting/bank-transactions/{$charge}/reverse", ['reason' => 'Keyed by mistake'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame(600.0, (float) $this->ledgerBalance('1100'));
        $this->postJson("/api/v1/accounting/bank-transactions/{$charge}/reverse", ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('error.code', 'BANK_TRANSACTION_NOT_POSTED');
        $this->assertAllJournalsBalanced();

        $second = $this->charge('10.00', '2026-12-09');
        $rec = $this->start('590.00');
        $this->putJson("/api/v1/accounting/reconciliations/{$rec['id']}/lines", ['line_ids' => $this->lineIds($rec)]);
        $this->postJson("/api/v1/accounting/reconciliations/{$rec['id']}/complete")->assertOk();
        $this->postJson("/api/v1/accounting/bank-transactions/{$second}/reverse", ['reason' => 'Too late'])->assertStatus(409)->assertJsonPath('error.code', 'BANK_TRANSACTION_RECONCILED');
        $this->getJson('/api/v1/accounting/bank-transactions')->assertOk()->assertJsonCount(2, 'data');
    }
}
