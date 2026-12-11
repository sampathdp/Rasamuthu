<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tax periods and the tax transaction register (input/output tax per posted document,
 * with the exact rate applied), tax adjustments and tax payments.
 * Also adds the deferred dimension foreign keys on journal_entry_lines now that the
 * referenced tables exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('open');
            $table->date('filed_on')->nullable();
            $table->string('filing_reference', 100)->nullable();
            $table->timestamps();

            $table->unique(['tax_type_id', 'start_date']);
        });

        Schema::create('tax_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_rate_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('tax_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('direction', 10);
            $table->date('transaction_date');
            $table->string('source_type', 60);
            $table->unsignedBigInteger('source_id');
            $table->string('source_reference', 60);
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->rate('rate_applied');
            $table->amount('taxable_amount');
            $table->amount('tax_amount');
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tax_type_id', 'direction', 'transaction_date']);
            $table->index(['source_type', 'source_id']);
        });
        DatabaseGuards::createTrigger('trg_tax_transactions_no_update', 'BEFORE', 'UPDATE', 'tax_transactions', DatabaseGuards::appendOnlyBody('tax_transactions'));
        DatabaseGuards::createTrigger('trg_tax_transactions_no_delete', 'BEFORE', 'DELETE', 'tax_transactions', DatabaseGuards::appendOnlyBody('tax_transactions'));

        Schema::create('tax_adjustments', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('adjustment_number', 40)->unique();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('direction', 10);
            $table->date('adjustment_date');
            $table->amount('amount');
            $table->foreignId('counter_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('reason', 500);
            $table->string('status', 20)->default('draft');
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();
        });

        Schema::create('tax_payments', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('payment_number', 40)->unique();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('payment_date');
            $table->amount('amount');
            $table->foreignId('cash_bank_account_id')->constrained()->restrictOnDelete();
            $table->string('reference', 100)->nullable();
            $table->string('status', 20)->default('draft');
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();
        });

        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            $table->foreign('supplier_id')->references('id')->on('suppliers')->restrictOnDelete();
            $table->foreign('cash_bank_account_id')->references('id')->on('cash_bank_accounts')->restrictOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->restrictOnDelete();
            $table->foreign('vehicle_id')->references('id')->on('vehicles')->restrictOnDelete();
            $table->foreign('sales_representative_id')->references('id')->on('sales_representatives')->restrictOnDelete();
            $table->foreign('tax_type_id')->references('id')->on('tax_types')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            foreach (['customer_id', 'supplier_id', 'cash_bank_account_id', 'warehouse_id', 'vehicle_id', 'sales_representative_id', 'tax_type_id'] as $column) {
                $table->dropForeign([$column]);
            }
        });
        Schema::dropIfExists('tax_payments');
        Schema::dropIfExists('tax_adjustments');
        DatabaseGuards::dropTrigger('trg_tax_transactions_no_delete');
        DatabaseGuards::dropTrigger('trg_tax_transactions_no_update');
        Schema::dropIfExists('tax_transactions');
        Schema::dropIfExists('tax_periods');
    }
};
