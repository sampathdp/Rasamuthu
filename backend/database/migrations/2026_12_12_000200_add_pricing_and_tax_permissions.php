<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2.2: permission codes for pricing, discount limits, discount overrides and tax-rate
 * approval.
 *
 * On an existing database the codes are inserted and granted to the "administrator" role only.
 * Who else may maintain prices, exceed discount limits or approve tax rates is a business
 * decision (docs/PHASE2_2_COMPLETION_REPORT.md), so no other role receives them implicitly.
 *
 * On a fresh database the permissions table is empty at this point and the migration does
 * nothing; AccessControlSeeder creates the codes from PermissionRegistry.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        'pricing.view' => 'View price lists, product prices, price history, price lookups, discount limits and commercial configuration',
        'pricing.manage' => 'Create and update price lists and product prices',
        'pricing.discounts.manage' => 'Create and update discount limits',
        'sales.discounts.override' => 'Apply discounts above the configured discount limits (audited)',
        'tax.rates.approve' => 'Approve tax rates and end-date approved tax rates',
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

            $administrator = DB::table('roles')->where('code', 'administrator')->value('id');
            if ($administrator === null) {
                return;
            }
            foreach (DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id') as $permissionId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $administrator, 'permission_id' => $permissionId, 'created_at' => $now]);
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
