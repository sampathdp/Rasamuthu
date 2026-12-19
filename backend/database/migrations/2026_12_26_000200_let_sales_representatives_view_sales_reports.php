<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sales representatives may open the daily summary and sales summary on the mobile app. The
 * reports limit them to their own sales and collections.
 *
 * On a fresh database the permissions table is empty and AccessControlSeeder grants this from
 * PermissionRegistry.
 */
return new class extends Migration
{
    private const PERMISSION = 'reports.sales.view';

    public function up(): void
    {
        $roleId = DB::table('roles')->where('code', 'sales_representative')->value('id');
        $permissionId = DB::table('permissions')->where('code', self::PERMISSION)->value('id');
        if ($roleId === null || $permissionId === null) {
            return;
        }

        DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => now()]);
    }

    public function down(): void
    {
        DB::table('permission_role')
            ->where('role_id', DB::table('roles')->where('code', 'sales_representative')->value('id'))
            ->where('permission_id', DB::table('permissions')->where('code', self::PERMISSION)->value('id'))
            ->delete();
    }
};
