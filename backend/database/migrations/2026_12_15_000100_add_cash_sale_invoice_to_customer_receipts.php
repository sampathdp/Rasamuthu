<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision BD-09: a cash sale is paid at the point of sale, so posting a cash invoice records
 * a receipt that settles it. This column links that receipt to its invoice. It is unique so a
 * cash invoice is never settled twice, and it lets reversing the invoice reverse the receipt.
 * Receipts recorded by hand keep it null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->foreignId('cash_sale_invoice_id')->nullable()->unique()->after('daily_sales_session_id')
                ->constrained('sales_invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_sale_invoice_id');
        });
    }
};
