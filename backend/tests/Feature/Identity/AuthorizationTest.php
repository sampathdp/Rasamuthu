<?php

namespace Tests\Feature\Identity;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Support\PermissionRegistry;
use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_seeded_permissions_match_the_registry_and_default_roles_exist(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(PermissionRegistry::all()), DB::table('permissions')->pluck('code')->all());

        foreach (array_keys(PermissionRegistry::defaultRoles()) as $code) {
            $this->assertDatabaseHas('roles', ['code' => $code]);
        }
        $this->assertDatabaseHas('roles', ['code' => Role::SUPER_ADMINISTRATOR]);
    }

    public function test_every_api_route_except_login_requires_authentication(): void
    {
        $unprotected = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v1/'))
            ->reject(fn ($route): bool => in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->map(fn ($route): string => $route->uri())
            ->values()
            ->all();

        $this->assertSame(['api/v1/auth/login'], $unprotected);
    }

    public function test_every_business_route_declares_a_permission(): void
    {
        $selfService = ['api/v1/auth/login', 'api/v1/auth/logout', 'api/v1/auth/me', 'api/v1/auth/change-password'];
        // Each report needs its own permissions, so these check them in the controller
        // (ReportCatalogue::allows). The Reporting tests prove a user without them gets nothing.
        $authorisedPerReport = [
            'api/v1/reports/catalog', 'api/v1/reports/filter-options', 'api/v1/reports/dashboard',
            'api/v1/reports/run/{key}', 'api/v1/reports/export/{key}',
        ];

        $missing = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v1/') && ! in_array($route->uri(), [...$selfService, ...$authorisedPerReport], true))
            ->reject(fn ($route): bool => collect($route->gatherMiddleware())->contains(fn ($m): bool => is_string($m) && str_starts_with($m, 'can:')))
            ->map(fn ($route): string => $route->uri())
            ->values()
            ->all();

        $this->assertSame([], $missing);

        $declared = collect(app('router')->getRoutes()->getRoutes())
            ->flatMap(fn ($route) => $route->gatherMiddleware())
            ->filter(fn ($m): bool => is_string($m) && str_starts_with($m, 'can:'))
            ->map(fn (string $m): string => substr($m, 4))
            ->unique();
        $this->assertSame([], $declared->diff(array_keys(PermissionRegistry::all()))->values()->all(), 'Routes reference permissions that do not exist.');
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        $this->actingWithPermissions(['sales.invoices.view']);

        $this->getJson('/api/v1/accounting/journal-entries')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $this->getJson('/api/v1/sales/invoices')->assertOk();
    }

    public function test_super_administrator_bypasses_permission_checks(): void
    {
        Sanctum::actingAs($this->superAdministrator());

        $this->getJson('/api/v1/accounting/journal-entries')->assertOk();
        $this->getJson('/api/v1/audit-logs')->assertOk();
    }

    public function test_inactive_user_with_a_valid_token_is_denied(): void
    {
        $user = $this->userWithPermissions(['sales.invoices.view']);
        $user->forceFill(['status' => 'suspended'])->save();
        Sanctum::actingAs($user->fresh());

        $this->getJson('/api/v1/sales/invoices')->assertForbidden();
    }

    public function test_permission_changes_take_effect_immediately(): void
    {
        $admin = $this->userWithPermissions(['roles.manage', 'roles.view', 'users.view']);
        $user = $this->userWithPermissions(['sales.invoices.view']);
        $role = Role::query()->create(['code' => 'auditor_test', 'name' => 'Auditor']);
        $user->roles()->attach($role->id);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/audit-logs')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/roles/{$role->code}", ['permissions' => ['audit.view']])->assertOk();

        Sanctum::actingAs(User::query()->find($user->id));
        $this->getJson('/api/v1/audit-logs')->assertOk();
    }

    public function test_role_assignment_is_audited(): void
    {
        $admin = $this->userWithPermissions(['roles.manage', 'users.view']);
        $target = User::factory()->create();
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/users/{$target->ulid}/roles", ['roles' => ['viewer']])->assertOk();

        $this->assertTrue($target->roles()->where('code', 'viewer')->exists());
        $this->assertDatabaseHas('audit_logs', ['event' => 'user_roles_changed', 'user_id' => $admin->id]);
    }

    public function test_ordinary_users_cannot_create_users_and_cannot_alter_audit_history(): void
    {
        $this->actingWithPermissions(['audit.view']);

        $this->postJson('/api/v1/users', ['name' => 'x', 'username' => 'x', 'password' => 'Abcdefgh1!xx'])->assertForbidden();

        $this->expectException(QueryException::class);
        DB::table('audit_logs')->update(['description' => 'tampered']);
    }
}
