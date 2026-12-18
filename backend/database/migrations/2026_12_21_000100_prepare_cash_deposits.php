<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash deposits. bank_deposits already records cheque deposit slips; a cash deposit moves an
 * amount from a cash account to a bank account and can carry a photo of the bank's slip
 * (stored in attachments). deposit_type tells the two apart.
 *
 * Adds accounting.deposits.view (every role that holds accounting.reports.view) and
 * accounting.deposits.manage (every role that holds accounting.journals.post). On a fresh
 * database the permissions table is empty and AccessControlSeeder creates the codes.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'accounting.deposits.view' => ['View bank deposits', 'accounting.reports.view'],
        'accounting.deposits.manage' => ['Record and reverse cash bank deposits', 'accounting.journals.post'],
    ];

    public function up(): void
    {
        Schema::table('bank_deposits', function (Blueprint $table) {
            $table->string('deposit_type', 10)->default('cheque')->after('deposit_number');
            $table->string('notes', 500)->nullable()->after('slip_number');
        });

        if (! DB::table('permissions')->exists()) {
            return;
        }
        $now = now();
        foreach (self::PERMISSIONS as $code => [$description, $like]) {
            DB::table('permissions')->insertOrIgnore(['code' => $code, 'module' => 'accounting', 'action' => substr($code, strrpos($code, '.') + 1), 'description' => $description, 'created_at' => $now, 'updated_at' => $now]);
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            $roleIds = DB::table('permission_role as pr')->join('permissions as p', 'p.id', '=', 'pr.permission_id')->where('p.code', $like)->pluck('pr.role_id');
            foreach ($roleIds as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('bank_deposits', function (Blueprint $table) {
            $table->dropColumn(['deposit_type', 'notes']);
        });
        $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
