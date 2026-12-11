<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable tax foundation. No rates are seeded: rates are entered and approved by the
 * client's accountant with effective dates. See docs/tax/TAX_DESIGN.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tax_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('applies_to', 20)->default('both');
            $table->boolean('is_recoverable')->default(true);
            $table->unsignedTinyInteger('calculation_order')->default(1);
            $table->boolean('is_compound')->default(false);
            $table->foreignId('output_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('input_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 1000)->nullable();
            $table->timestamps();
        });

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_category_id')->constrained()->restrictOnDelete();
            $table->rate('rate');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('legal_reference', 255)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->userStamps();
            $table->timestamps();

            $table->unique(['tax_type_id', 'tax_category_id', 'effective_from'], 'uq_tax_rates_effective');
        });
        DatabaseGuards::addCheck('tax_rates', 'chk_tax_rates_rate', 'rate >= 0 AND rate <= 100');
        DatabaseGuards::addCheck('tax_rates', 'chk_tax_rates_dates', 'effective_to IS NULL OR effective_to >= effective_from');

        Schema::create('tax_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_type_id')->constrained()->restrictOnDelete();
            $table->string('registration_number', 60);
            $table->date('registered_from');
            $table->date('registered_to')->nullable();
            $table->string('filing_frequency', 20)->default('monthly');
            $table->timestamps();

            $table->unique(['company_id', 'tax_type_id', 'registered_from'], 'uq_tax_registrations_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_registrations');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('tax_types');
        Schema::dropIfExists('tax_categories');
    }
};
