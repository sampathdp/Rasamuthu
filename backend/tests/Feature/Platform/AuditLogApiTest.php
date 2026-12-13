<?php

namespace Tests\Feature\Platform;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class AuditLogApiTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    private function entry(string $module, string $event, string $createdAtUtc, ?User $user = null, ?string $description = null): AuditLog
    {
        return AuditLog::query()->create([
            'user_id' => $user?->id,
            'event' => $event,
            'module' => $module,
            'description' => $description,
            'created_at' => $createdAtUtc,
        ]);
    }

    public function test_date_filters_cover_whole_business_days(): void
    {
        // Asia/Colombo is UTC+05:30: 2026-12-05 local runs from 2026-12-04 18:30 to 2026-12-05 18:30 UTC.
        $this->entry('test_audit', 'before', '2026-12-04 18:29:00');
        $first = $this->entry('test_audit', 'inside', '2026-12-04 18:30:00');
        $last = $this->entry('test_audit', 'inside', '2026-12-05 18:29:00');
        $this->entry('test_audit', 'after', '2026-12-05 18:30:00');
        $this->actingWithPermissions(['audit.view']);

        $ids = $this->getJson('/api/v1/audit-logs?module=test_audit&date_from=2026-12-05&date_to=2026-12-05')
            ->assertOk()
            ->json('data.*.id');

        $this->assertEqualsCanonicalizing([$first->ulid, $last->ulid], $ids);
    }

    public function test_filters_by_user_public_id_and_description_search(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $match = $this->entry('test_audit', 'updated', '2026-12-05 08:00:00', $alice, 'Changed credit limit of customer C-001');
        $this->entry('test_audit', 'updated', '2026-12-05 08:00:00', $alice, 'Changed price list');
        $this->entry('test_audit', 'updated', '2026-12-05 08:00:00', $bob, 'Changed credit limit of customer C-002');
        $this->actingWithPermissions(['audit.view']);

        $this->getJson("/api/v1/audit-logs?module=test_audit&user_id={$alice->ulid}&search=credit")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->ulid)
            ->assertJsonPath('data.0.user_detail.id', $alice->ulid)
            ->assertJsonPath('data.0.user', $alice->username);
    }

    public function test_the_response_lists_available_modules_and_events(): void
    {
        $this->entry('test_audit', 'exported', '2026-12-05 08:00:00');
        $this->actingWithPermissions(['audit.view']);

        $meta = $this->getJson('/api/v1/audit-logs')->assertOk()->json('meta');

        $this->assertContains('test_audit', $meta['modules']);
        $this->assertContains('exported', $meta['events']);
        $this->assertArrayHasKey('last_page', $meta);
    }

    public function test_an_end_date_before_the_start_date_is_rejected(): void
    {
        $this->actingWithPermissions(['audit.view']);

        $this->getJson('/api/v1/audit-logs?date_from=2026-12-05&date_to=2026-12-04')->assertUnprocessable();
    }
}
