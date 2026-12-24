<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a line's unit price came from: batch (a stock layer), list (price list), manual (typed),
 * printed (already on a receipt printed by the phone) or free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $table->string('price_source', 10)->nullable()->after('unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $table->dropColumn('price_source');
        });
    }
};
