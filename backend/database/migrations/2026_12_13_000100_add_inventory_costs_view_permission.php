<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security fix: cost and valuation fields (products.standard_cost, inventory average_unit_cost /
 * total_value, movement and adjustment costs) are now gated by "inventory.costs.view" instead of
 * being returned to everyone with product or inventory view access.
 *
 * On an existing database the code is inserted and granted to every role that can already read
 * products or inventory, except "sales_representative", so only representatives lose access.
 * Roles created later receive it through PermissionRegistry / the role editor.
 *
 * On a fresh database the permissions table is empty at this point and the migration does
 * nothing; AccessControlSeeder creates the code from PermissionRegistry.
 */
return new class extends Migration
{
    private const CODE = 'inventory.costs.view';

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();
            DB::table('permissions')->insertOrIgnore([
                'code' => self::CODE, 'module' => 'inventory', 'action' => 'view',
                'description' => 'View product costs, stock valuation and movement costs (withheld from sales representatives)',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $permissionId = DB::table('permissions')->where('code', self::CODE)->value('id');

            $roleIds = DB::table('permission_role as pr')
                ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                ->join('roles as r', 'r.id', '=', 'pr.role_id')
                ->whereIn('p.code', ['inventory.view', 'master_data.products.view'])
                ->where('r.code', '<>', 'sales_representative')
                ->distinct()
                ->pluck('pr.role_id');

            foreach ($roleIds as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
            }
        });
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('code', self::CODE)->value('id');
        if ($id !== null) {
            DB::table('permission_role')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
