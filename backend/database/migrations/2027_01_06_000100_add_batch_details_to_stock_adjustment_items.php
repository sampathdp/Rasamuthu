<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch reference and batch sale prices of an incoming adjustment line (opening stock). Posting
 * copies both onto the stock layer the line creates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->string('batch_reference', 60)->nullable()->after('batch_id');
            $table->json('sale_prices')->nullable()->after('unit_cost');
        });
    }

    public function down(): void
    {
        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->dropColumn(['batch_reference', 'sale_prices']);
        });
    }
};
