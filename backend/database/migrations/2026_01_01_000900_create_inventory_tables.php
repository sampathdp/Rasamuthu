<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Warehouses and the transaction-ledger based inventory.
 *
 * stock_movements is the single source of truth (append-only). inventory_balances and
 * inventory_valuations are projections maintained in the same database transaction as the
 * movement insert, and can be rebuilt/reconciled from the ledger at any time.
 * Sales representatives carry stock as warehouses of type "representative".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('warehouse_type', 30);
            $table->foreignId('sales_representative_id')->nullable()->unique()->constrained('sales_representatives')->restrictOnDelete();
            $table->boolean('allow_negative_stock')->default(false);
            $table->boolean('is_sellable_stock')->default(true);
            $table->foreignId('inventory_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('address', 300)->nullable();
            $table->boolean('is_active')->default(true);
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['warehouse_type', 'is_active']);
        });

        Schema::create('warehouse_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code']);
        });

        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('batch_number', 60);
            $table->date('manufactured_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'batch_number']);
            $table->index('expires_on');
        });

        Schema::create('inventory_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->unsignedBigInteger('batch_key')->storedAs('IFNULL(`batch_id`, 0)');
            $table->quantity('quantity_on_hand');
            $table->quantity('quantity_reserved');
            $table->unsignedBigInteger('last_stock_movement_id')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'warehouse_id', 'location_id', 'batch_key'], 'uq_inventory_balances_bucket');
            $table->index(['warehouse_id', 'product_id']);
        });

        Schema::create('inventory_valuations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->quantity('quantity');
            $table->decimal('total_value', 20, 4)->default(0);
            $table->unitCost('average_unit_cost');
            $table->unsignedBigInteger('last_stock_movement_id')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'warehouse_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('posting_key', 191)->unique();
            $table->string('movement_type', 40);
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->foreignId('counterpart_warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->foreignId('entered_unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->decimal('entered_quantity', 18, 4);
            $table->conversionFactor();
            $table->unitCost('unit_cost');
            $table->decimal('total_cost', 20, 4);
            $table->decimal('bucket_quantity_after', 18, 4);
            $table->decimal('valuation_quantity_after', 18, 4);
            $table->decimal('valuation_value_after', 20, 4);
            $table->date('movement_date');
            $table->string('source_type', 60);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('source_line_id')->nullable();
            $table->string('source_reference', 60)->nullable();
            $table->foreignId('reverses_movement_id')->nullable()->unique()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'warehouse_id', 'movement_date', 'id'], 'idx_stock_movements_product_wh_date');
            $table->index(['warehouse_id', 'movement_date']);
            $table->index(['source_type', 'source_id']);
            $table->index(['movement_type', 'movement_date']);
        });
        DatabaseGuards::addCheck('stock_movements', 'chk_stock_movements_quantity', 'quantity <> 0 AND unit_cost >= 0');
        DatabaseGuards::createTrigger('trg_stock_movements_no_update', 'BEFORE', 'UPDATE', 'stock_movements', DatabaseGuards::appendOnlyBody('stock_movements'));
        DatabaseGuards::createTrigger('trg_stock_movements_no_delete', 'BEFORE', 'DELETE', 'stock_movements', DatabaseGuards::appendOnlyBody('stock_movements'));

        Schema::create('stock_adjustment_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('direction', 10)->default('both');
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('adjustment_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_adjustment_reason_id')->constrained()->restrictOnDelete();
            $table->date('adjustment_date');
            $table->string('status', 20)->default('draft');
            $table->decimal('total_value', 20, 4)->default(0);
            $table->string('notes', 1000)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['status', 'adjustment_date']);
        });

        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->string('direction', 3);
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitCost('unit_cost');
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['stock_adjustment_id', 'line_number']);
        });
        DatabaseGuards::addCheck('stock_adjustment_items', 'chk_stock_adjustment_items_qty', "quantity > 0 AND direction IN ('in', 'out')");

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('transfer_number', 40)->unique();
            $table->string('transfer_type', 30)->default('standard');
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('transfer_date');
            $table->string('status', 20)->default('draft');
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['status', 'transfer_date']);
            $table->index(['destination_warehouse_id', 'transfer_date']);
        });
        DatabaseGuards::addCheck('stock_transfers', 'chk_stock_transfers_warehouses', 'source_warehouse_id <> destination_warehouse_id');

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('destination_location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitCost('unit_cost');
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->timestamps();

            $table->unique(['stock_transfer_id', 'line_number']);
        });
        DatabaseGuards::addCheck('stock_transfer_items', 'chk_stock_transfer_items_qty', 'quantity > 0');

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('count_number', 40)->unique();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->date('count_date');
            $table->string('status', 20)->default('draft');
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->userStamps();
            $table->timestamps();
        });

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->decimal('system_quantity', 18, 4)->default(0);
            $table->decimal('counted_quantity', 18, 4)->nullable();
            $table->decimal('variance_quantity', 18, 4)->default(0);
            $table->unitCost('unit_cost');
            $table->decimal('variance_value', 20, 4)->default(0);
            $table->foreignId('counted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['stock_count_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('stock_adjustment_items');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('stock_adjustment_reasons');
        DatabaseGuards::dropTrigger('trg_stock_movements_no_delete');
        DatabaseGuards::dropTrigger('trg_stock_movements_no_update');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('inventory_valuations');
        Schema::dropIfExists('inventory_balances');
        Schema::dropIfExists('inventory_batches');
        Schema::dropIfExists('warehouse_locations');
        Schema::dropIfExists('warehouses');
    }
};
