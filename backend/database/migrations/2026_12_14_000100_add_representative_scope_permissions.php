<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 1a security fixes (docs/system-audit/SECURITY_AUDIT.md SEC-02, SEC-04, SEC-05).
 *
 * - collections.receipts.view_all / expenses.view_all: receipts and expenses are now row-scoped
 *   to the caller's own sales representative, like invoices. Granted to every existing role that
 *   can already view them, except "sales_representative", so only representatives lose access
 *   to other representatives' documents.
 * - sales.prices.override / sales.free_issue.create: entering a non-configured price on a web
 *   invoice and marking lines as free issues were open to anyone who could create invoices.
 *   Granted to every existing role that can create invoices, except "sales_representative",
 *   so existing office users keep the behaviour they had.
 *
 * On a fresh database the permissions table is empty here and AccessControlSeeder creates the
 * codes from PermissionRegistry.
 */
return new class extends Migration
{
    /** @var array<string, array{description: string, module: string, granted_with: list<string>}> */
    private const PERMISSIONS = [
        'collections.receipts.view_all' => [
            'description' => 'View receipts of all sales representatives',
            'module' => 'collections',
            'granted_with' => ['collections.receipts.view'],
        ],
        'expenses.view_all' => [
            'description' => 'View expenses of all sales representatives',
            'module' => 'expenses',
            'granted_with' => ['expenses.view'],
        ],
        'sales.prices.override' => [
            'description' => 'Enter a selling price other than the configured price on web invoices (never below the minimum price)',
            'module' => 'sales',
            'granted_with' => ['sales.invoices.create'],
        ],
        'sales.free_issue.create' => [
            'description' => 'Mark invoice lines as free issues (zero price; cost charged to the free-issue expense)',
            'module' => 'sales',
            'granted_with' => ['sales.invoices.create'],
        ],
    ];

    public function up(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now();
            foreach (self::PERMISSIONS as $code => $definition) {
                DB::table('permissions')->insertOrIgnore([
                    'code' => $code, 'module' => $definition['module'], 'action' => substr($code, strrpos($code, '.') + 1),
                    'description' => $definition['description'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $permissionId = DB::table('permissions')->where('code', $code)->value('id');

                $roleIds = DB::table('permission_role as pr')
                    ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
                    ->join('roles as r', 'r.id', '=', 'pr.role_id')
                    ->whereIn('p.code', $definition['granted_with'])
                    ->where('r.code', '<>', 'sales_representative')
                    ->distinct()
                    ->pluck('pr.role_id');

                foreach ($roleIds as $roleId) {
                    DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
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
