<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Route management permissions. On an existing database they are granted to "administrator"
 * and "sales_manager" (both), and "viewer" (view only), matching PermissionRegistry. The sales
 * representative role receives neither. On a fresh database AccessControlSeeder creates them.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        'distribution.routes.view' => 'View sales routes, visiting-day schedules and customer route assignments',
        'distribution.routes.manage' => 'Create and update routes, plan representatives/vehicles by weekday and assign customers to routes',
    ];

    /** @var array<string, list<string>> */
    private const GRANTS = [
        'administrator' => ['distribution.routes.view', 'distribution.routes.manage'],
        'sales_manager' => ['distribution.routes.view', 'distribution.routes.manage'],
        'viewer' => ['distribution.routes.view'],
    ];

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();
            foreach (self::PERMISSIONS as $code => $description) {
                DB::table('permissions')->insertOrIgnore([
                    'code' => $code, 'module' => 'distribution', 'action' => substr($code, strrpos($code, '.') + 1),
                    'description' => $description, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('permissions')->where('code', 'gps.view')
                ->update(['description' => 'View GPS monitoring: latest representative locations and route history', 'updated_at' => $now]);

            $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id', 'code');
            foreach (self::GRANTS as $roleCode => $codes) {
                $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
                if ($roleId === null) {
                    continue;
                }
                foreach ($codes as $code) {
                    DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$code], 'created_at' => $now]);
                }
            }
        });
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
