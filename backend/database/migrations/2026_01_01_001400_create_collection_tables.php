<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer collections and accounts receivable: receipts, receipt tenders (cash, cheque,
 * transfer), invoice allocations, bank deposit items and the append-only customer sub-ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_receipts', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('receipt_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('daily_sales_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('receipt_date');
            $table->char('currency_code', 3);
            $table->amount('total_amount');
            $table->amount('allocated_amount');
            $table->amount('unallocated_amount');
            $table->string('status', 20)->default('draft');
            $table->originColumns();
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['customer_id', 'receipt_date']);
            $table->index(['sales_representative_id', 'receipt_date']);
            $table->index(['status', 'receipt_date']);
        });
        DatabaseGuards::addCheck('customer_receipts', 'chk_customer_receipts_amounts', 'total_amount > 0 AND allocated_amount >= 0 AND unallocated_amount >= 0');

        Schema::create('customer_receipt_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_receipt_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('cheque_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->string('reference', 100)->nullable();
            $table->timestamps();

            $table->unique(['customer_receipt_id', 'line_number']);
        });
        DatabaseGuards::addCheck('customer_receipt_payments', 'chk_customer_receipt_payments_amount', 'amount > 0');

        Schema::create('customer_receipt_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->string('status', 20)->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['sales_invoice_id', 'status']);
            $table->index(['customer_receipt_id', 'status']);
        });
        DatabaseGuards::addCheck('customer_receipt_allocations', 'chk_customer_receipt_allocations_amount', 'amount > 0');

        Schema::create('bank_deposit_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_deposit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_receipt_payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('cheque_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->timestamps();
        });
        DatabaseGuards::addCheck('bank_deposit_items', 'chk_bank_deposit_items_amount', 'amount > 0');

        Schema::create('customer_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->string('document_type', 60);
            $table->unsignedBigInteger('document_id');
            $table->string('document_number', 60);
            $table->amount('debit');
            $table->amount('credit');
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['customer_id', 'entry_date', 'id']);
            $table->index(['document_type', 'document_id']);
        });
        DatabaseGuards::createTrigger('trg_customer_ledger_no_update', 'BEFORE', 'UPDATE', 'customer_ledger_entries', DatabaseGuards::appendOnlyBody('customer_ledger_entries'));
        DatabaseGuards::createTrigger('trg_customer_ledger_no_delete', 'BEFORE', 'DELETE', 'customer_ledger_entries', DatabaseGuards::appendOnlyBody('customer_ledger_entries'));
    }

    public function down(): void
    {
        DatabaseGuards::dropTrigger('trg_customer_ledger_no_delete');
        DatabaseGuards::dropTrigger('trg_customer_ledger_no_update');
        Schema::dropIfExists('customer_ledger_entries');
        Schema::dropIfExists('bank_deposit_items');
        Schema::dropIfExists('customer_receipt_allocations');
        Schema::dropIfExists('customer_receipt_payments');
        Schema::dropIfExists('customer_receipts');
    }
};
