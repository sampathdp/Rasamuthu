<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the public id (ULID) of the document a mobile transaction created, so a retried
 * transaction acknowledged as "duplicate" returns the same server_id as the first response
 * (docs/system-audit/API_GAP_ANALYSIS.md, mobile gap G15). Rows processed before this
 * migration keep a null value; the app falls back to the invoice number for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_transactions', function (Blueprint $table) {
            $table->char('server_public_id', 26)->nullable()->after('server_reference');
        });
    }

    public function down(): void
    {
        Schema::table('sync_transactions', function (Blueprint $table) {
            $table->dropColumn('server_public_id');
        });
    }
};
