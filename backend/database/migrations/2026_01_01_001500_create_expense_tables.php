<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expenses entered by office users or sales representatives (mobile). Attachments
 * (bills, receipts) live in the shared attachments table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('expense_categories')->restrictOnDelete();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->boolean('requires_approval')->default(true);
            $table->boolean('is_available_on_mobile')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('expense_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->date('expense_date');
            $table->string('payee_name', 150)->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('net_amount');
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('tax_amount');
            $table->amount('total_amount');
            $table->foreignId('payment_method_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('paid_from_account_id')->nullable()->constrained('cash_bank_accounts')->restrictOnDelete();
            $table->string('reference', 100)->nullable();
            $table->string('description', 1000)->nullable();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('daily_sales_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('rejection_reason', 500)->nullable();
            $table->originColumns();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['status', 'expense_date']);
            $table->index(['expense_category_id', 'expense_date']);
            $table->index(['vehicle_id', 'expense_date']);
            $table->index(['sales_representative_id', 'expense_date']);
        });
        DatabaseGuards::addCheck('expenses', 'chk_expenses_amounts', 'net_amount > 0 AND tax_amount >= 0 AND total_amount = net_amount + tax_amount');
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
