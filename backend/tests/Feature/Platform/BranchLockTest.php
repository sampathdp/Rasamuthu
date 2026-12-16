<?php

namespace Tests\Feature\Platform;

use App\Modules\Core\Models\Branch;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class BranchLockTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, UsesSeededDatabase;

    private Branch $other;

    private Customer $own;

    private Customer $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->other = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'RSM']);
        $this->own = $this->customer();
        $this->foreign = Customer::factory()->create(['branch_id' => $this->other->id]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function actingLocked(array $permissions): User
    {
        $user = $this->userWithPermissions($permissions, ['branch_locked' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_lists_and_records_of_another_branch_are_hidden(): void
    {
        $this->actingLocked(['master_data.customers.view', 'master_data.customers.view_all', 'master_data.lookups.view']);

        $codes = $this->getJson('/api/v1/master-data/customers')->assertOk()->json('data.*.code');
        $this->assertSame([$this->own->code], $codes);

        $this->getJson("/api/v1/master-data/customers/{$this->foreign->ulid}")->assertNotFound();
        $this->getJson('/api/v1/master-data/branches')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_an_unlocked_user_sees_every_branch(): void
    {
        $this->actingWithPermissions(['master_data.customers.view', 'master_data.customers.view_all']);

        $this->getJson('/api/v1/master-data/customers')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_record_cannot_be_written_to_another_branch(): void
    {
        $this->actingLocked(['master_data.customers.view', 'master_data.customers.view_all', 'master_data.customers.update']);

        $this->patchJson("/api/v1/master-data/customers/{$this->own->ulid}", ['branch_id' => $this->other->ulid])
            ->assertForbidden();
        $this->assertSame($this->branch->id, (int) $this->own->fresh()?->branch_id);
    }

    public function test_reports_are_forced_to_the_own_branch(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '50');
        $this->actingLocked(['accounting.reports.view', 'inventory.view', 'inventory.view_all', 'reports.receivables.view']);

        $this->getJson('/api/v1/inventory/balances')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/inventory/dashboard')->assertOk();
        $this->getJson('/api/v1/reports/receivables-aging?as_of=2026-12-31')->assertOk();
        $this->getJson("/api/v1/accounting/reports/trial-balance?date_to=2026-12-31&branch_id={$this->other->id}")->assertOk();

        $warehouse->newQuery()->withoutGlobalScopes()->whereKey($warehouse->id)->update(['branch_id' => $this->other->id]);
        $this->getJson('/api/v1/inventory/balances')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_group_permissions_are_removed_from_a_locked_user(): void
    {
        $user = $this->actingLocked(['users.manage', 'users.view', 'master_data.customers.view']);

        $this->assertFalse($user->hasPermission('users.manage'));
        $this->assertTrue($user->hasPermission('master_data.customers.view'));
        $this->getJson('/api/v1/users')->assertForbidden();
    }

    public function test_a_lock_needs_a_default_branch(): void
    {
        Sanctum::actingAs($this->superAdministrator());

        $this->postJson('/api/v1/users', [
            'name' => 'Locked', 'username' => 'locked_user', 'password' => 'Temporary-Pass-1', 'branch_locked' => true,
        ], ['Idempotency-Key' => 'lock-without-branch'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BRANCH_REQUIRED');
    }
}
