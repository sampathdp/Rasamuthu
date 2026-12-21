<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The part of a receipt that pays the customer's opening balance (the old outstanding brought
 * from the previous system). It has no invoice to allocate to, so it is kept on the receipt:
 * total = allocated to invoices + allocated to the opening balance + unallocated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->amount('opening_allocated_amount')->after('allocated_amount');
        });
    }

    public function down(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->dropColumn('opening_allocated_amount');
        });
    }
};
