<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales and distribution: free-issue schemes, sales invoices (web and mobile share one table),
 * per-line tax breakdown, sales returns, customer credit notes and their allocations.
 *
 * amount_paid / amount_credited / balance_due are maintained only by the allocation service
 * under a row lock and are reconcilable from the allocation tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('free_issue_schemes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->quantity('buy_base_quantity');
            $table->foreignId('free_product_id')->constrained('products')->restrictOnDelete();
            $table->quantity('free_base_quantity');
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->userStamps();
            $table->timestamps();
        });

        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('invoice_number', 40)->unique();
            $table->string('invoice_type', 30)->default('standard');
            $table->string('sale_type', 10);
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('daily_sales_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_route_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('price_list_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_term_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('invoice_date');
            $table->date('due_date');
            $table->char('currency_code', 3);
            $table->boolean('prices_include_tax')->default(false);
            $table->amount('gross_total');
            $table->amount('line_discount_total');
            $table->amount('invoice_discount_amount');
            $table->amount('net_total');
            $table->amount('tax_total');
            $table->amount('rounding_adjustment');
            $table->amount('grand_total');
            $table->amount('amount_paid');
            $table->amount('amount_credited');
            $table->amount('balance_due');
            $table->amount('cost_total');
            $table->string('payment_status', 20)->default('unpaid');
            $table->string('status', 20)->default('draft');
            $table->originColumns();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['customer_id', 'payment_status', 'due_date']);
            $table->index(['sales_representative_id', 'invoice_date']);
            $table->index(['status', 'invoice_date']);
            $table->index(['branch_id', 'invoice_date']);
            $table->index(['vehicle_id', 'invoice_date']);
        });
        DatabaseGuards::addCheck('sales_invoices', 'chk_sales_invoices_balance', 'balance_due >= 0 AND amount_paid >= 0 AND amount_credited >= 0 AND grand_total >= 0');

        Schema::create('sales_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitPrice('unit_price');
            $table->amount('gross_amount');
            $table->rate('discount_percent');
            $table->amount('discount_amount');
            $table->amount('net_amount');
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('tax_amount');
            $table->amount('line_total');
            $table->boolean('is_free_issue')->default(false);
            $table->foreignId('free_issue_scheme_id')->nullable()->constrained()->restrictOnDelete();
            $table->unitCost('unit_cost');
            $table->amount('cost_amount');
            $table->quantity('returned_base_quantity');
            $table->timestamps();

            $table->unique(['sales_invoice_id', 'line_number']);
            $table->index(['product_id', 'sales_invoice_id']);
        });
        DatabaseGuards::addCheck('sales_invoice_items', 'chk_sales_invoice_items_values', 'quantity > 0 AND unit_price >= 0 AND discount_amount >= 0');

        Schema::create('sales_invoice_item_taxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_rate_id')->constrained()->restrictOnDelete();
            $table->rate('rate');
            $table->amount('taxable_amount');
            $table->amount('tax_amount');
            $table->timestamps();

            $table->unique(['sales_invoice_item_id', 'tax_type_id'], 'uq_sales_invoice_item_taxes');
        });

        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('return_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('daily_sales_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('return_date');
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('draft');
            $table->amount('net_total');
            $table->amount('tax_total');
            $table->amount('grand_total');
            $table->amount('cost_total');
            $table->originColumns();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['customer_id', 'return_date']);
            $table->index(['sales_representative_id', 'return_date']);
        });

        Schema::create('sales_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_return_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('sales_invoice_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->string('stock_condition', 20);
            $table->foreignId('return_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('return_location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitPrice('unit_price');
            $table->amount('net_amount');
            $table->amount('tax_amount');
            $table->amount('line_total');
            $table->unitCost('unit_cost');
            $table->timestamps();

            $table->unique(['sales_return_id', 'line_number']);
        });
        DatabaseGuards::addCheck('sales_return_items', 'chk_sales_return_items_qty', "quantity > 0 AND stock_condition IN ('sellable', 'damaged', 'expired')");

        Schema::create('customer_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('credit_note_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_return_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->date('credit_note_date');
            $table->string('reason', 500)->nullable();
            $table->amount('net_total');
            $table->amount('tax_total');
            $table->amount('grand_total');
            $table->amount('allocated_amount');
            $table->string('status', 20)->default('draft');
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['customer_id', 'credit_note_date']);
        });

        Schema::create('customer_credit_note_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_credit_note_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->string('description', 255);
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->amount('net_amount');
            $table->amount('tax_amount');
            $table->amount('line_total');
            $table->timestamps();

            $table->unique(['customer_credit_note_id', 'line_number'], 'uq_customer_credit_note_items_line');
        });

        Schema::create('customer_credit_note_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_credit_note_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->amount('amount');
            $table->string('status', 20)->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['sales_invoice_id', 'status']);
        });
        DatabaseGuards::addCheck('customer_credit_note_allocations', 'chk_customer_credit_note_alloc_amount', 'amount > 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credit_note_allocations');
        Schema::dropIfExists('customer_credit_note_items');
        Schema::dropIfExists('customer_credit_notes');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
        Schema::dropIfExists('sales_invoice_item_taxes');
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('free_issue_schemes');
    }
};
