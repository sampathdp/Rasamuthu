<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sales representatives may set a customer as cash or credit and enter or correct its opening
 * balance from the mobile app. CustomerController still limits them to their own customers.
 *
 * Opening balances get their own permission so representatives do not need
 * "accounting.journals.post"; every role holding that one keeps the ability.
 *
 * On a fresh database the permissions table is empty here and AccessControlSeeder grants these
 * from PermissionRegistry.
 */
return new class extends Migration
{
    private const OPENING = 'master_data.customers.manage_opening_balance';

    private const CREDIT = 'master_data.customers.manage_credit';

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();
            DB::table('permissions')->insertOrIgnore([
                'code' => self::OPENING, 'module' => 'master_data', 'action' => 'manage_opening_balance',
                'description' => 'Enter and correct customer opening balances',
                'created_at' => $now, 'updated_at' => $now,
            ]);

            $ids = DB::table('permissions')->whereIn('code', [self::OPENING, self::CREDIT])->pluck('id', 'code');
            $representative = DB::table('roles')->where('code', 'sales_representative')->value('id');
            $posters = DB::table('permission_role')
                ->where('permission_id', DB::table('permissions')->where('code', 'accounting.journals.post')->value('id'))
                ->pluck('role_id');

            $grants = [];
            foreach ($posters->push($representative)->filter()->unique() as $roleId) {
                $grants[] = ['role_id' => $roleId, 'permission_id' => $ids[self::OPENING], 'created_at' => $now];
            }
            if ($representative !== null && isset($ids[self::CREDIT])) {
                $grants[] = ['role_id' => $representative, 'permission_id' => $ids[self::CREDIT], 'created_at' => $now];
            }
            DB::table('permission_role')->insertOrIgnore($grants);
        });
    }

    public function down(): void
    {
        DB::table('permission_role')
            ->where('role_id', DB::table('roles')->where('code', 'sales_representative')->value('id'))
            ->whereIn('permission_id', DB::table('permissions')->where('code', self::CREDIT)->pluck('id'))
            ->delete();

        $ids = DB::table('permissions')->where('code', self::OPENING)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
