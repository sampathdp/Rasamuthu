<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bank reconciliation. A reconciliation ties one bank account's ledger lines to its bank
 * statement: the accountant ticks the ledger lines that appear on the statement, and the
 * reconciliation completes when the statement closing balance equals the statement opening
 * balance plus the ticked lines. A ledger line can be ticked in only one reconciliation.
 *
 * Adds accounting.reconciliation.view (every role that holds accounting.reports.view) and
 * accounting.reconciliation.manage (every role that holds accounting.journals.post). On a
 * fresh database the permissions table is empty and AccessControlSeeder creates the codes.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'accounting.reconciliation.view' => ['View bank reconciliations', 'accounting.reports.view'],
        'accounting.reconciliation.manage' => ['Reconcile bank accounts and record bank charges and interest', 'accounting.journals.post'],
    ];

    public function up(): void
    {
        Schema::create('bank_reconciliation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_reconciliation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('journal_entry_line_id')->unique()->constrained('journal_entry_lines')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->timestamps();
        });

        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->string('notes', 500)->nullable()->after('difference');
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
        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->dropColumn('notes');
        });
        Schema::dropIfExists('bank_reconciliation_lines');
        $ids = DB::table('permissions')->whereIn('code', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
