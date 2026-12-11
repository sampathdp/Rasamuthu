<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing and accounts payable: purchase orders, goods received notes (GRN),
 * purchase invoices (3-way match via GRN-not-invoiced clearing account), supplier payments
 * and allocations, purchase returns, supplier credit notes and the supplier sub-ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('order_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->char('currency_code', 3);
            $table->string('status', 30)->default('draft');
            $table->amount('subtotal');
            $table->amount('discount_total');
            $table->amount('tax_total');
            $table->amount('grand_total');
            $table->string('notes', 1000)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['supplier_id', 'order_date']);
            $table->index(['status', 'order_date']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitPrice('unit_price');
            $table->amount('discount_amount');
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('tax_amount');
            $table->amount('line_total');
            $table->quantity('received_base_quantity');
            $table->timestamps();

            $table->unique(['purchase_order_id', 'line_number']);
        });

        Schema::create('goods_received_notes', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('grn_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->date('received_date');
            $table->string('supplier_delivery_reference', 60)->nullable();
            $table->string('status', 20)->default('draft');
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['supplier_id', 'received_date']);
            $table->index(['status', 'received_date']);
        });

        Schema::create('goods_received_note_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_received_note_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->quantity('rejected_base_quantity');
            $table->unitCost('unit_cost');
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->quantity('invoiced_base_quantity');
            $table->timestamps();

            $table->unique(['goods_received_note_id', 'line_number'], 'uq_grn_items_line');
        });
        DatabaseGuards::addCheck('goods_received_note_items', 'chk_grn_items_qty', 'quantity > 0');

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('invoice_number', 40)->unique();
            $table->string('supplier_invoice_number', 60);
            $table->string('invoice_type', 30)->default('standard');
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('invoice_date');
            $table->date('due_date');
            $table->char('currency_code', 3);
            $table->boolean('prices_include_tax')->default(false);
            $table->amount('subtotal');
            $table->amount('discount_total');
            $table->amount('tax_total');
            $table->amount('grand_total');
            $table->amount('amount_paid');
            $table->amount('amount_credited');
            $table->amount('balance_due');
            $table->string('payment_status', 20)->default('unpaid');
            $table->string('status', 20)->default('draft');
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->unique(['supplier_id', 'supplier_invoice_number'], 'uq_purchase_invoices_supplier_ref');
            $table->index(['supplier_id', 'payment_status', 'due_date']);
            $table->index(['status', 'invoice_date']);
        });
        DatabaseGuards::addCheck('purchase_invoices', 'chk_purchase_invoices_balance', 'balance_due >= 0 AND amount_paid >= 0 AND amount_credited >= 0');

        Schema::create('purchase_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('goods_received_note_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->foreignId('unit_id')->nullable()->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitPrice('unit_price');
            $table->amount('discount_amount');
            $table->amount('net_amount');
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('tax_amount');
            $table->amount('line_total');
            $table->timestamps();

            $table->unique(['purchase_invoice_id', 'line_number']);
        });

        Schema::create('purchase_invoice_item_taxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_invoice_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_rate_id')->constrained()->restrictOnDelete();
            $table->rate('rate');
            $table->amount('taxable_amount');
            $table->amount('tax_amount');
            $table->timestamps();

            $table->unique(['purchase_invoice_item_id', 'tax_type_id'], 'uq_purchase_invoice_item_taxes');
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('payment_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->date('payment_date');
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('cheque_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->amount('allocated_amount');
            $table->amount('unallocated_amount');
            $table->string('reference', 100)->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['supplier_id', 'payment_date']);
        });
        DatabaseGuards::addCheck('supplier_payments', 'chk_supplier_payments_amounts', 'amount > 0 AND allocated_amount >= 0 AND unallocated_amount >= 0');

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_invoice_id')->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->string('status', 20)->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['purchase_invoice_id', 'status']);
        });
        DatabaseGuards::addCheck('supplier_payment_allocations', 'chk_supplier_payment_allocations_amount', 'amount > 0');

        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('return_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('goods_received_note_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->date('return_date');
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('draft');
            $table->amount('subtotal');
            $table->amount('tax_total');
            $table->amount('grand_total');
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['supplier_id', 'return_date']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('purchase_invoice_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitPrice('unit_price');
            $table->amount('tax_amount');
            $table->amount('line_total');
            $table->unitCost('unit_cost');
            $table->timestamps();

            $table->unique(['purchase_return_id', 'line_number']);
        });

        Schema::create('supplier_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('credit_note_number', 40)->unique();
            $table->string('supplier_reference', 60)->nullable();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_return_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->date('credit_note_date');
            $table->string('reason', 500)->nullable();
            $table->amount('subtotal');
            $table->amount('tax_total');
            $table->amount('grand_total');
            $table->amount('allocated_amount');
            $table->string('status', 20)->default('draft');
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['supplier_id', 'credit_note_date']);
        });

        Schema::create('supplier_credit_note_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_credit_note_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_invoice_id')->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->string('status', 20)->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['purchase_invoice_id', 'status'], 'idx_supplier_cn_alloc_invoice_status');
        });

        Schema::create('supplier_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->string('document_type', 60);
            $table->unsignedBigInteger('document_id');
            $table->string('document_number', 60);
            $table->amount('debit');
            $table->amount('credit');
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['supplier_id', 'entry_date', 'id']);
            $table->index(['document_type', 'document_id']);
        });
        DatabaseGuards::createTrigger('trg_supplier_ledger_no_update', 'BEFORE', 'UPDATE', 'supplier_ledger_entries', DatabaseGuards::appendOnlyBody('supplier_ledger_entries'));
        DatabaseGuards::createTrigger('trg_supplier_ledger_no_delete', 'BEFORE', 'DELETE', 'supplier_ledger_entries', DatabaseGuards::appendOnlyBody('supplier_ledger_entries'));
    }

    public function down(): void
    {
        DatabaseGuards::dropTrigger('trg_supplier_ledger_no_delete');
        DatabaseGuards::dropTrigger('trg_supplier_ledger_no_update');
        Schema::dropIfExists('supplier_ledger_entries');
        Schema::dropIfExists('supplier_credit_note_allocations');
        Schema::dropIfExists('supplier_credit_notes');
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('purchase_invoice_item_taxes');
        Schema::dropIfExists('purchase_invoice_items');
        Schema::dropIfExists('purchase_invoices');
        Schema::dropIfExists('goods_received_note_items');
        Schema::dropIfExists('goods_received_notes');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
    }
};
