<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * sales.invoices.edit: editing an invoice is for administrators only. Super administrators
 * bypass permission checks and need no grant.
 *
 * On a fresh database the permissions table is empty here and AccessControlSeeder creates the
 * code from PermissionRegistry.
 */
return new class extends Migration
{
    private const CODE = 'sales.invoices.edit';

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();
            DB::table('permissions')->insertOrIgnore([
                'code' => self::CODE, 'module' => 'sales', 'action' => 'edit',
                'description' => 'Edit sales invoices (a posted invoice is reversed and reissued)',
                'created_at' => $now, 'updated_at' => $now,
            ]);

            $permissionId = DB::table('permissions')->where('code', self::CODE)->value('id');
            $roleId = DB::table('roles')->where('code', 'administrator')->value('id');
            if ($roleId !== null) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
            }
        });
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('code', self::CODE)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
