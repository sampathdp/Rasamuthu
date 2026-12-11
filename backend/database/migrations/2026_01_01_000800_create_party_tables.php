<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customers and suppliers with their contacts and addresses, plus payment terms and
 * customer categories. Opening balances are NOT stored here: they are posted as
 * opening-balance documents so they can be allocated and are traceable in the ledgers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_terms', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->unsignedSmallInteger('due_days')->default(0);
            $table->boolean('is_credit')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('customer_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->foreignId('default_price_list_id')->nullable()->constrained('price_lists')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('code', 30)->unique();
            $table->string('name', 200);
            $table->string('business_name', 200)->nullable();
            $table->foreignId('customer_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_route_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('default_sales_representative_id')->nullable()->constrained('sales_representatives')->restrictOnDelete();
            $table->foreignId('price_list_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_term_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('business_registration_number', 50)->nullable();
            $table->string('vat_registration_number', 50)->nullable();
            $table->string('nic_number', 20)->nullable();
            $table->boolean('is_credit_allowed')->default(false);
            $table->amount('credit_limit');
            $table->unsignedSmallInteger('credit_days')->default(0);
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
            $table->index(['sales_route_id', 'status']);
            $table->index(['default_sales_representative_id', 'status']);
        });
        DatabaseGuards::addCheck('customers', 'chk_customers_credit_limit', 'credit_limit >= 0');

        Schema::create('customer_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('designation', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('mobile', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('address_type', 20)->default('billing');
            $table->string('line1', 200);
            $table->string('line2', 200)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('code', 30)->unique();
            $table->string('name', 200);
            $table->string('business_name', 200)->nullable();
            $table->foreignId('payment_term_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('business_registration_number', 50)->nullable();
            $table->string('vat_registration_number', 50)->nullable();
            $table->unsignedSmallInteger('credit_days')->default(0);
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_name', 150)->nullable();
            $table->string('bank_account_number', 40)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
        });

        Schema::create('supplier_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('designation', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('mobile', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('supplier_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('address_type', 20)->default('billing');
            $table->string('line1', 200);
            $table->string('line2', 200)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_addresses');
        Schema::dropIfExists('supplier_contacts');
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('customer_contacts');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('customer_categories');
        Schema::dropIfExists('payment_terms');
    }
};
