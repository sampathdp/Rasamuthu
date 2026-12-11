<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash and bank management: banks, cash/bank accounts (each mapped 1:1 to a GL account),
 * payment methods, cheques, bank transactions and reconciliations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('swift_code', 11)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cash_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('account_kind', 20);
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('bank_branch', 100)->nullable();
            $table->string('account_number', 40)->nullable();
            $table->char('currency_code', 3);
            $table->foreignId('gl_account_id')->unique()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->unique(['bank_id', 'account_number']);
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 60);
            $table->string('method_type', 20);
            $table->boolean('requires_reference')->default(false);
            $table->foreignId('default_cash_bank_account_id')->nullable()->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cheques', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('direction', 10);
            $table->string('cheque_number', 30);
            $table->foreignId('bank_id')->constrained()->restrictOnDelete();
            $table->string('bank_branch', 100)->nullable();
            $table->date('cheque_date');
            $table->amount('amount');
            $table->string('drawer_name', 150)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('issued_from_account_id')->nullable()->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignId('deposited_to_account_id')->nullable()->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->date('deposited_on')->nullable();
            $table->date('cleared_on')->nullable();
            $table->date('returned_on')->nullable();
            $table->string('return_reason', 255)->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->unique(['direction', 'bank_id', 'cheque_number', 'cheque_date'], 'uq_cheques_identity');
            $table->index(['status', 'cheque_date']);
            $table->index(['customer_id', 'status']);
        });
        DatabaseGuards::addCheck('cheques', 'chk_cheques_amount', 'amount > 0');

        Schema::create('bank_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('cash_bank_account_id')->constrained()->restrictOnDelete();
            $table->date('statement_date');
            $table->amount('statement_opening_balance');
            $table->amount('statement_closing_balance');
            $table->amount('book_balance');
            $table->amount('difference');
            $table->string('status', 20)->default('draft');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->userStamps();
            $table->timestamps();

            $table->unique(['cash_bank_account_id', 'statement_date']);
        });

        Schema::create('bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('transaction_number', 40)->unique();
            $table->foreignId('cash_bank_account_id')->constrained()->restrictOnDelete();
            $table->date('transaction_date');
            $table->string('transaction_type', 30);
            $table->amount('amount');
            $table->foreignId('counter_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('transfer_to_account_id')->nullable()->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->string('reference', 100)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('bank_reconciliation_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('cleared_on')->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['cash_bank_account_id', 'transaction_date']);
            $table->index(['status', 'transaction_date']);
        });
        DatabaseGuards::addCheck('bank_transactions', 'chk_bank_transactions_amount', 'amount > 0');

        Schema::create('bank_deposits', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('deposit_number', 40)->unique();
            $table->foreignId('cash_bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_cash_bank_account_id')->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->date('deposit_date');
            $table->string('slip_number', 60)->nullable();
            $table->amount('total_amount');
            $table->string('status', 20)->default('draft');
            $table->foreignId('deposited_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['cash_bank_account_id', 'deposit_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_deposits');
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_reconciliations');
        Schema::dropIfExists('cheques');
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('cash_bank_accounts');
        Schema::dropIfExists('banks');
    }
};
