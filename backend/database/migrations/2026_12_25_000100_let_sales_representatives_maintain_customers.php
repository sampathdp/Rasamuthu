<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sales representatives may add and edit customers from the mobile app. CustomerController still
 * limits them to customers of their own representative, and credit terms stay with
 * "master_data.customers.manage_credit".
 *
 * On a fresh database the permissions table is empty and AccessControlSeeder grants these from
 * PermissionRegistry.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['master_data.customers.create', 'master_data.customers.update'];

    public function up(): void
    {
        $roleId = DB::table('roles')->where('code', 'sales_representative')->value('id');
        if ($roleId === null) {
            return;
        }

        $now = now();
        foreach (DB::table('permissions')->whereIn('code', self::PERMISSIONS)->pluck('id') as $permissionId) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('permission_role')
            ->where('role_id', DB::table('roles')->where('code', 'sales_representative')->value('id'))
            ->whereIn('permission_id', DB::table('permissions')->whereIn('code', self::PERMISSIONS)->pluck('id'))
            ->delete();
    }
};
