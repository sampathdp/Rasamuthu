<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A vehicle load, return or damage hand-over is a stock transfer that also carries the paperwork:
 * a sheet number, the representative and vehicle it concerns, and who received it. Stock moves
 * when the sheet is issued (posted); the representative's confirmation is an acknowledgement.
 *
 * confirmation_status: null for ordinary transfers, "pending" once a load is issued and waiting
 * for the representative, "confirmed" after receipt (returns and damage hand-overs are confirmed
 * at issue because the warehouse staff are present).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->string('loading_sheet_number', 40)->nullable()->unique()->after('transfer_number');
            $table->foreignId('vehicle_id')->nullable()->after('destination_warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->after('vehicle_id')->constrained('sales_representatives')->restrictOnDelete();
            $table->string('confirmation_status', 20)->nullable()->after('status');
            $table->foreignId('received_by')->nullable()->after('confirmation_status')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable()->after('received_by');
            $table->string('reason', 200)->nullable()->after('notes');

            $table->index(['vehicle_id', 'transfer_date']);
            $table->index(['sales_representative_id', 'transfer_date']);
            $table->index(['transfer_type', 'transfer_date']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropIndex(['vehicle_id', 'transfer_date']);
            $table->dropIndex(['sales_representative_id', 'transfer_date']);
            $table->dropIndex(['transfer_type', 'transfer_date']);
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('sales_representative_id');
            $table->dropConstrainedForeignId('vehicle_id');
            $table->dropColumn(['loading_sheet_number', 'confirmation_status', 'confirmed_at', 'reason']);
        });
    }
};
