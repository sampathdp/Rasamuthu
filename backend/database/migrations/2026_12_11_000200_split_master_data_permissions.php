<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2.1: replaces the coarse "master_data.view" / "master_data.manage" permissions with
 * per-resource permissions.
 *
 * Roles that held the old permissions keep equivalent access: "view" maps to every new read
 * permission (including customers.view_all, because before this phase nothing restricted
 * customer visibility) and "manage" to every new write permission. Credit control
 * (master_data.customers.manage_credit) is NOT granted automatically: it is a business
 * decision (docs/PHASE2_1_COMPLETION_REPORT.md).
 *
 * On a fresh database the permissions table is empty at this point and the migration does
 * nothing; AccessControlSeeder then creates the new codes from PermissionRegistry.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const VIEW = [
        'master_data.lookups.view' => 'View master-data reference lists (branches, tax categories, payment terms, price lists, customer categories, sales routes)',
        'master_data.products.view' => 'View products, product categories and units of measure',
        'master_data.customers.view' => 'View customers',
        'master_data.customers.view_all' => 'View customers of all sales representatives',
        'master_data.suppliers.view' => 'View suppliers',
        'master_data.warehouses.view' => 'View warehouses',
        'master_data.vehicles.view' => 'View vehicles and vehicle assignments',
        'master_data.representatives.view' => 'View sales representatives',
    ];

    /** @var array<string, string> */
    private const MANAGE = [
        'master_data.products.create' => 'Create products',
        'master_data.products.update' => 'Update products and their alternative units',
        'master_data.products.deactivate' => 'Activate, deactivate and archive products',
        'master_data.categories.manage' => 'Create, update and archive product categories',
        'master_data.units.manage' => 'Create, update and delete units of measure',
        'master_data.customers.create' => 'Create customers',
        'master_data.customers.update' => 'Update and activate/deactivate customers',
        'master_data.suppliers.create' => 'Create suppliers',
        'master_data.suppliers.update' => 'Update and activate/deactivate suppliers',
        'master_data.warehouses.manage' => 'Create, update and activate/deactivate warehouses',
        'master_data.vehicles.manage' => 'Create and update vehicles and assign them',
        'master_data.representatives.manage' => 'Create and update sales representatives, link users, assign branches',
    ];

    public function up(): void
    {
        $oldView = DB::table('permissions')->where('code', 'master_data.view')->value('id');
        $oldManage = DB::table('permissions')->where('code', 'master_data.manage')->value('id');
        if ($oldView === null && $oldManage === null) {
            return;
        }

        DB::transaction(function () use ($oldView, $oldManage): void {
            $now = now();
            foreach (self::VIEW + self::MANAGE as $code => $description) {
                $parts = explode('.', $code);
                DB::table('permissions')->insertOrIgnore([
                    'code' => $code, 'module' => $parts[0], 'action' => end($parts), 'description' => $description,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $ids = DB::table('permissions')->pluck('id', 'code');
            $this->carryOver($oldView, array_map(fn (string $code): int => (int) $ids[$code], array_keys(self::VIEW)));
            $this->carryOver($oldManage, array_map(fn (string $code): int => (int) $ids[$code], array_keys(self::MANAGE)));

            DB::table('permissions')->whereIn('code', ['master_data.view', 'master_data.manage'])->delete();
        });
    }

    public function down(): void
    {
        $now = now();
        DB::table('permissions')->insertOrIgnore([
            ['code' => 'master_data.view', 'module' => 'master_data', 'action' => 'view', 'description' => 'View master data (products, customers, suppliers, warehouses, vehicles)', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'master_data.manage', 'module' => 'master_data', 'action' => 'manage', 'description' => 'Create and update master data', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $ids = DB::table('permissions')->pluck('id', 'code');

        foreach (['master_data.view' => array_keys(self::VIEW), 'master_data.manage' => array_keys(self::MANAGE)] as $old => $newCodes) {
            $roleIds = DB::table('permission_role')
                ->whereIn('permission_id', DB::table('permissions')->whereIn('code', $newCodes)->pluck('id'))
                ->distinct()->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$old], 'created_at' => $now]);
            }
        }

        DB::table('permissions')->where('code', 'like', 'master_data.%.%')->delete();
    }

    /**
     * @param  list<int>  $newPermissionIds
     */
    private function carryOver(mixed $oldPermissionId, array $newPermissionIds): void
    {
        if ($oldPermissionId === null) {
            return;
        }

        $now = now();
        foreach (DB::table('permission_role')->where('permission_id', $oldPermissionId)->pluck('role_id') as $roleId) {
            foreach ($newPermissionIds as $permissionId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
            }
        }
    }
};
