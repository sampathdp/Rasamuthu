<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Representative stock isolation. "inventory.view" used to expose every warehouse to everybody who held
 * it, including sales representatives. Now:
 *  - "inventory.view_all" sees every warehouse and the stock dashboard;
 *  - "inventory.view" alone sees only the user's own representative warehouse;
 *  - "inventory.loading_sheets.confirm" lets a representative confirm receipt of their loading sheet.
 *
 * On an existing database "inventory.view_all" is granted to every role that already holds
 * "inventory.view" except "sales_representative"; that role receives the confirm permission.
 * On a fresh database the permissions table is empty and AccessControlSeeder creates the codes
 * from PermissionRegistry.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'inventory.view_all' => 'View stock of every warehouse and representative, and the stock dashboard',
        'inventory.loading_sheets.confirm' => 'Confirm receipt of a loading sheet for the user own representative stock',
    ];

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();
            foreach (self::PERMISSIONS as $code => $description) {
                $parts = explode('.', $code);
                DB::table('permissions')->insertOrIgnore([
                    'code' => $code, 'module' => $parts[0], 'action' => end($parts), 'description' => $description,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $viewAll = DB::table('permissions')->where('code', 'inventory.view_all')->value('id');
            $confirm = DB::table('permissions')->where('code', 'inventory.loading_sheets.confirm')->value('id');

            $roleIds = DB::table('permission_role as pr')
                ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                ->join('roles as r', 'r.id', '=', 'pr.role_id')
                ->where('p.code', 'inventory.view')
                ->where('r.code', '<>', 'sales_representative')
                ->distinct()
                ->pluck('pr.role_id');
            foreach ($roleIds as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $viewAll, 'created_at' => $now]);
            }

            $repRoleId = DB::table('roles')->where('code', 'sales_representative')->value('id');
            if ($repRoleId !== null) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $repRoleId, 'permission_id' => $confirm, 'created_at' => $now]);
            }
        });
    }

    public function down(): void
    {
        foreach (array_keys(self::PERMISSIONS) as $code) {
            $id = DB::table('permissions')->where('code', $code)->value('id');
            if ($id !== null) {
                DB::table('permission_role')->where('permission_id', $id)->delete();
                DB::table('permissions')->where('id', $id)->delete();
            }
        }
    }
};
