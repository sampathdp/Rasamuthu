<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product master data. One product table serves raw materials, packaging materials,
 * semi-finished (bulk) goods and finished goods so manufacturing (Phase 2) reuses the same
 * inventory ledger. Quantities are always stored in the product's base unit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units_of_measure', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 60);
            $table->string('uom_category', 20);
            $table->decimal('ratio_to_category_base', 20, 8)->default(1);
            $table->boolean('is_category_base')->default(false);
            $table->unsignedTinyInteger('decimal_places')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('product_categories')->restrictOnDelete();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->foreignId('revenue_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('cogs_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('inventory_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('code', 40)->unique();
            $table->string('barcode', 60)->nullable()->unique();
            $table->string('name', 200);
            $table->string('short_name', 60)->nullable();
            $table->text('description')->nullable();
            $table->foreignId('product_category_id')->constrained()->restrictOnDelete();
            $table->string('product_type', 30);
            $table->foreignId('base_unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->foreignId('sales_unit_id')->nullable()->constrained('units_of_measure')->restrictOnDelete();
            $table->foreignId('purchase_unit_id')->nullable()->constrained('units_of_measure')->restrictOnDelete();
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_stock_tracked')->default(true);
            $table->boolean('is_batch_tracked')->default(false);
            $table->boolean('is_sellable')->default(true);
            $table->boolean('is_purchasable')->default(true);
            $table->boolean('is_manufactured')->default(false);
            $table->string('valuation_method', 30)->default('weighted_average');
            $table->decimal('net_weight_grams', 14, 4)->nullable();
            $table->unsignedSmallInteger('shelf_life_days')->nullable();
            $table->quantity('reorder_level');
            $table->quantity('reorder_quantity');
            $table->unitCost('standard_cost');
            $table->string('status', 20)->default('active');
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['product_type', 'status']);
            $table->index(['product_category_id', 'status']);
            $table->index('name');
        });

        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->conversionFactor('factor_to_base');
            $table->string('barcode', 60)->nullable()->unique();
            $table->boolean('is_sales_unit')->default(true);
            $table->boolean('is_purchase_unit')->default(true);
            $table->timestamps();

            $table->unique(['product_id', 'unit_id']);
        });
        DatabaseGuards::addCheck('product_units', 'chk_product_units_factor', 'factor_to_base > 0');

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->char('currency_code', 3);
            $table->boolean('prices_include_tax')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->unitPrice('price');
            $table->unitPrice('minimum_price');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->unique(['price_list_id', 'product_id', 'unit_id', 'effective_from'], 'uq_product_prices_effective');
            $table->index(['product_id', 'effective_from']);
        });
        DatabaseGuards::addCheck('product_prices', 'chk_product_prices_non_negative', 'price >= 0 AND minimum_price >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_prices');
        Schema::dropIfExists('price_lists');
        Schema::dropIfExists('product_units');
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('units_of_measure');
    }
};
