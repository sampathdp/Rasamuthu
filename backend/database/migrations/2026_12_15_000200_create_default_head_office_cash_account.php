<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cash sales now record their receipt into a cash account (decision BD-09), but installations
 * seeded with the production seeders have no cash account and no screen to add one yet. This
 * creates one for the head-office branch on GL 1010 "Cash in Hand", only when the database has
 * no cash account at all and that GL account is not already linked to another cash/bank
 * account. On a fresh database (no branches yet) and on databases that already have cash
 * accounts it does nothing. Without any cash account, cash sales still post but stay unpaid.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('cash_bank_accounts')->where('account_kind', 'cash')->exists()) {
            return;
        }

        $branch = DB::table('branches')->where('is_head_office', true)->orderBy('id')->first()
            ?? DB::table('branches')->orderBy('id')->first();
        $glAccountId = DB::table('accounts')->where('code', '1010')->value('id');
        if ($branch === null || $glAccountId === null || DB::table('cash_bank_accounts')->where('gl_account_id', $glAccountId)->exists()) {
            return;
        }

        $code = DB::table('cash_bank_accounts')->where('code', 'CASH-HO')->exists() ? 'CASH-HO-'.Str::upper(Str::random(4)) : 'CASH-HO';

        DB::table('cash_bank_accounts')->insert([
            'ulid' => (string) Str::ulid(),
            'code' => $code,
            'name' => 'Cash in hand - '.$branch->name,
            'account_kind' => 'cash',
            'branch_id' => $branch->id,
            'currency_code' => config('erp.base_currency', 'LKR'),
            'gl_account_id' => $glAccountId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The account may already carry receipts, so it is left in place.
     */
    public function down(): void {}
};
