<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cheque register. The cheques table existed without a service. A received cheque is often
 * recorded from a mobile receipt that carries only the cheque number, so the drawer's bank
 * becomes optional. The register also remembers which cash/bank account holds a received
 * cheque (custody) and the deposit slip that took it to the bank.
 *
 * Statuses: received cheques go in_hand, deposited, cleared or returned; issued cheques go
 * issued, cleared or cancelled.
 *
 * Adds accounting.cheques.view (every role that holds accounting.reports.view) and
 * accounting.cheques.manage (every role that holds accounting.journals.post). On a fresh
 * database the permissions table is empty and AccessControlSeeder creates the codes.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'accounting.cheques.view' => ['View the cheque register', 'accounting.reports.view'],
        'accounting.cheques.manage' => ['Deposit, clear, return and cancel cheques', 'accounting.journals.post'],
    ];

    public function up(): void
    {
        Schema::table('cheques', function (Blueprint $table) {
            $table->foreignId('bank_id')->nullable()->change();
            $table->foreignId('custody_account_id')->nullable()->after('issued_from_account_id')->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->foreignId('bank_deposit_id')->nullable()->after('deposited_on')->constrained('bank_deposits')->restrictOnDelete();
            $table->date('received_on')->nullable()->after('cheque_date');
            $table->string('notes', 500)->nullable();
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
        foreach (array_keys(self::PERMISSIONS) as $code) {
            $id = DB::table('permissions')->where('code', $code)->value('id');
            if ($id !== null) {
                DB::table('permission_role')->where('permission_id', $id)->delete();
                DB::table('permissions')->where('id', $id)->delete();
            }
        }
        Schema::table('cheques', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_deposit_id');
            $table->dropConstrainedForeignId('custody_account_id');
            $table->dropColumn(['received_on', 'notes']);
        });
    }
};
