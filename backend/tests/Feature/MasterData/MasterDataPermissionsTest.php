<?php

namespace Tests\Feature\MasterData;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Support\PermissionRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class MasterDataPermissionsTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_coarse_permissions_are_replaced_and_existing_role_grants_are_carried_over(): void
    {
        $now = now();
        $oldView = DB::table('permissions')->insertGetId(['code' => 'master_data.view', 'module' => 'master_data', 'action' => 'view', 'created_at' => $now, 'updated_at' => $now]);
        $oldManage = DB::table('permissions')->insertGetId(['code' => 'master_data.manage', 'module' => 'master_data', 'action' => 'manage', 'created_at' => $now, 'updated_at' => $now]);
        $viewer = Role::query()->create(['code' => 'legacy_viewer', 'name' => 'Legacy viewer']);
        $editor = Role::query()->create(['code' => 'legacy_editor', 'name' => 'Legacy editor']);
        DB::table('permission_role')->insert([
            ['role_id' => $viewer->id, 'permission_id' => $oldView],
            ['role_id' => $editor->id, 'permission_id' => $oldView],
            ['role_id' => $editor->id, 'permission_id' => $oldManage],
        ]);

        $migration = require database_path('migrations/2026_12_11_000200_split_master_data_permissions.php');
        $migration->up();

        $this->assertDatabaseMissing('permissions', ['code' => 'master_data.view']);
        $this->assertDatabaseMissing('permissions', ['code' => 'master_data.manage']);

        $viewerCodes = $viewer->permissions()->pluck('code')->all();
        $this->assertContains('master_data.customers.view', $viewerCodes);
        $this->assertContains('master_data.customers.view_all', $viewerCodes);
        $this->assertNotContains('master_data.products.create', $viewerCodes);

        $editorCodes = $editor->permissions()->pluck('code')->all();
        $this->assertContains('master_data.products.create', $editorCodes);
        $this->assertContains('master_data.warehouses.manage', $editorCodes);
        $this->assertNotContains('master_data.customers.manage_credit', $editorCodes, 'Credit control must never be granted implicitly.');
    }

    public function test_an_existing_sales_representative_role_gains_customer_create_and_update(): void
    {
        $role = Role::query()->where('code', 'sales_representative')->firstOrFail();
        $codes = ['master_data.customers.create', 'master_data.customers.update'];
        DB::table('permission_role')->where('role_id', $role->id)
            ->whereIn('permission_id', DB::table('permissions')->whereIn('code', $codes)->pluck('id'))
            ->delete();

        $migration = require database_path('migrations/2026_12_25_000100_let_sales_representatives_maintain_customers.php');
        $migration->up();

        $granted = $role->permissions()->pluck('code')->all();
        foreach ($codes as $code) {
            $this->assertContains($code, $granted);
        }
    }

    public function test_existing_roles_gain_customer_credit_and_opening_balance_rights(): void
    {
        $codes = ['master_data.customers.manage_credit', 'master_data.customers.manage_opening_balance'];
        DB::table('permission_role')->whereIn('permission_id', DB::table('permissions')->whereIn('code', $codes)->pluck('id'))->delete();

        $migration = require database_path('migrations/2026_12_29_000100_let_sales_representatives_set_customer_credit_and_opening_balance.php');
        $migration->up();

        $representative = Role::query()->where('code', 'sales_representative')->firstOrFail()->permissions()->pluck('code')->all();
        foreach ($codes as $code) {
            $this->assertContains($code, $representative);
        }
        $this->assertNotContains('accounting.journals.post', $representative);
        $accountant = Role::query()->where('code', 'accountant')->firstOrFail()->permissions()->pluck('code')->all();
        $this->assertContains('master_data.customers.manage_opening_balance', $accountant);
    }

    public function test_default_role_templates_keep_credit_control_with_administrators_and_representatives(): void
    {
        $holders = collect(PermissionRegistry::defaultRoles())
            ->filter(fn (array $role): bool => in_array('master_data.customers.manage_credit', $role['permissions'], true))
            ->keys()->all();

        $this->assertSame(['administrator', 'sales_representative'], $holders);
        $this->assertNotContains('master_data.customers.view_all', PermissionRegistry::defaultRoles()['sales_representative']['permissions']);
        $this->assertSame([], array_values(array_diff(
            collect(PermissionRegistry::defaultRoles())->flatMap(fn (array $role) => $role['permissions'])->unique()->all(),
            array_keys(PermissionRegistry::all()),
        )), 'Role templates reference unknown permissions.');
    }
}
