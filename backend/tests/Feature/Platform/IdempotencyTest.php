<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->actingWithPermissions(['accounting.journals.create', 'accounting.journals.post']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $amount = '1000.00'): array
    {
        return [
            'branch_id' => $this->branch->id,
            'entry_date' => '2026-12-05',
            'narration' => 'Capital',
            'post' => true,
            'lines' => [['account_code' => '1100', 'debit' => $amount], ['account_code' => '3010', 'credit' => $amount]],
        ];
    }

    public function test_retrying_with_the_same_key_replays_the_first_response_without_reposting(): void
    {
        $first = $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'retry-1'])->assertCreated();
        $second = $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'retry-1'])->assertCreated();

        $second->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.entry_number'), $second->json('data.entry_number'));
        $this->assertSame(1, DB::table('journal_entries')->count());
    }

    public function test_reusing_a_key_for_a_different_payload_is_rejected(): void
    {
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'k-2'])->assertCreated();

        $this->postJson('/api/v1/accounting/journal-entries', $this->payload('2000.00'), ['Idempotency-Key' => 'k-2'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, DB::table('journal_entries')->count());
    }

    public function test_failed_requests_release_the_key_so_a_corrected_retry_succeeds(): void
    {
        $bad = $this->payload();
        $bad['lines'][1]['credit'] = '999.00';

        $this->postJson('/api/v1/accounting/journal-entries', $bad, ['Idempotency-Key' => 'k-3'])->assertStatus(422);
        $this->assertSame(0, DB::table('idempotency_keys')->count());

        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'k-3'])->assertCreated();
    }

    public function test_a_request_still_in_progress_returns_409(): void
    {
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'k-4'])->assertCreated();
        DB::table('idempotency_keys')->where('idempotency_key', 'k-4')->update(['completed_at' => null, 'updated_at' => now()]);

        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'k-4'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_REQUEST_IN_PROGRESS');
    }

    public function test_keys_are_scoped_per_user(): void
    {
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'shared'])->assertCreated();

        $this->actingWithPermissions(['accounting.journals.create', 'accounting.journals.post']);
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'shared'])
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(2, DB::table('journal_entries')->count());
    }

    public function test_malformed_keys_are_rejected(): void
    {
        $this->postJson('/api/v1/accounting/journal-entries', $this->payload(), ['Idempotency-Key' => 'bad key with spaces'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_INVALID');
    }
}
