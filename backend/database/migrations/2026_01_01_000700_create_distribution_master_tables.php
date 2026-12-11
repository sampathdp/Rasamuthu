<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distribution master data: vehicles, sales representatives, sales routes and
 * vehicle/representative assignment history.
 *
 * Phase 3 will add sales_representatives.employee_id once the employees table exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('registration_number', 20)->unique();
            $table->string('vehicle_type', 30);
            $table->string('make', 60)->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedSmallInteger('manufacture_year')->nullable();
            $table->decimal('load_capacity_kg', 10, 2)->nullable();
            $table->string('ownership', 20)->default('owned');
            $table->date('revenue_licence_expiry')->nullable();
            $table->date('insurance_expiry')->nullable();
            $table->date('emission_test_expiry')->nullable();
            $table->unsignedInteger('current_odometer_km')->nullable();
            $table->string('status', 20)->default('active');
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('sales_representatives', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('nic_number', 20)->nullable()->unique();
            $table->string('phone', 30)->nullable();
            $table->date('joined_on')->nullable();
            $table->amount('cash_holding_limit');
            $table->string('status', 20)->default('active');
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('vehicle_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_route_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('driver_name', 150)->nullable();
            $table->timestamp('assigned_from');
            $table->timestamp('assigned_to')->nullable();
            $table->string('notes', 500)->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['vehicle_id', 'assigned_from']);
            $table->index(['sales_representative_id', 'assigned_from']);
        });
        DatabaseGuards::addCheck('vehicle_assignments', 'chk_vehicle_assignments_dates', 'assigned_to IS NULL OR assigned_to > assigned_from');
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_assignments');
        Schema::dropIfExists('sales_representatives');
        Schema::dropIfExists('sales_routes');
        Schema::dropIfExists('vehicles');
    }
};
