<?php

namespace Tests\Feature\Identity;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class UserAdministrationTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private const ADMIN_PERMISSIONS = ['users.view', 'users.manage', 'roles.view', 'roles.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_a_user_administrator_cannot_take_over_a_super_administrator_account(): void
    {
        $super = $this->superAdministrator();
        $originalHash = $super->password;
        $this->actingWithPermissions(self::ADMIN_PERMISSIONS);

        $this->postJson("/api/v1/users/{$super->ulid}/reset-password", ['temporary_password' => 'Takeover123x'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PROTECTED_USER');
        $this->patchJson("/api/v1/users/{$super->ulid}", ['status' => 'suspended'])->assertForbidden();
        $this->patchJson("/api/v1/users/{$super->ulid}", ['email' => 'attacker@example.test'])->assertForbidden();
        $this->putJson("/api/v1/users/{$super->ulid}/roles", ['roles' => ['viewer']])->assertForbidden();

        $fresh = $super->fresh();
        $this->assertSame($originalHash, $fresh->password);
        $this->assertSame('active', $fresh->status->value);
        $this->assertTrue($fresh->roles()->where('code', Role::SUPER_ADMINISTRATOR)->exists());
    }

    public function test_a_super_administrator_can_reset_another_super_administrators_password(): void
    {
        $other = $this->superAdministrator();
        Sanctum::actingAs($this->superAdministrator());

        $this->postJson("/api/v1/users/{$other->ulid}/reset-password", ['temporary_password' => 'Temporary123x'])->assertOk();

        $this->assertTrue(Hash::check('Temporary123x', $other->fresh()->password));
        $this->assertTrue($other->fresh()->must_change_password);
    }

    public function test_an_administrator_cannot_change_the_status_of_their_own_account(): void
    {
        $admin = $this->actingWithPermissions(self::ADMIN_PERMISSIONS);

        $this->patchJson("/api/v1/users/{$admin->ulid}", ['status' => 'disabled'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'CANNOT_CHANGE_OWN_STATUS');
        $this->patchJson("/api/v1/users/{$admin->ulid}", ['name' => 'Renamed Admin', 'status' => 'active'])->assertOk();

        $this->assertSame('active', $admin->fresh()->status->value);
    }

    public function test_users_are_created_with_a_branch_public_id_and_return_their_default_branch(): void
    {
        $this->actingWithPermissions(self::ADMIN_PERMISSIONS);

        $this->postJson('/api/v1/users', [
            'name' => 'New Representative',
            'username' => 'new_rep',
            'password' => 'Initial123x',
            'default_branch_id' => $this->branch->ulid,
            'roles' => ['sales_representative'],
        ])
            ->assertCreated()
            ->assertJsonPath('data.default_branch.id', $this->branch->ulid)
            ->assertJsonPath('data.roles', ['sales_representative'])
            ->assertJsonPath('data.must_change_password', true);

        $this->assertSame($this->branch->id, User::query()->where('username', 'new_rep')->value('default_branch_id'));
    }

    public function test_assigning_roles_when_creating_a_user_needs_roles_manage(): void
    {
        $this->actingWithPermissions(['users.view', 'users.manage']);
        $payload = ['name' => 'Escalation Probe', 'username' => 'probe_user', 'password' => 'Initial123x'];

        $this->postJson('/api/v1/users', $payload + ['roles' => ['accountant']])->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'probe_user']);

        $this->postJson('/api/v1/users', $payload)->assertCreated()->assertJsonPath('data.roles', []);
    }

    public function test_the_role_list_includes_how_many_users_hold_each_role(): void
    {
        $role = Role::query()->create(['code' => 'count_test', 'name' => 'Count test']);
        User::factory()->count(2)->create()->each(fn (User $u) => $u->roles()->attach($role->id));
        $this->actingWithPermissions(self::ADMIN_PERMISSIONS);

        $row = collect($this->getJson('/api/v1/roles')->assertOk()->json('data'))->firstWhere('code', 'count_test');

        $this->assertSame(2, $row['users_count']);
    }
}
