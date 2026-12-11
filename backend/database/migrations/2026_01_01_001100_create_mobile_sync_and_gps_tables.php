<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline mobile synchronisation, GPS tracking and the representative's daily sales session.
 *
 * Every mobile-originated transaction carries a client-generated ULID. The unique constraints
 * on (sync_transactions.client_transaction_id) and on each business document's
 * client_reference make retries idempotent. See docs/mobile/OFFLINE_SYNC_DESIGN.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_devices', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('device_identifier', 100)->unique();
            $table->string('platform', 20);
            $table->string('model', 100)->nullable();
            $table->string('os_version', 30)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('registered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->foreignId('mobile_device_id')->nullable()->after('tokenable_id')->constrained()->nullOnDelete();
        });

        Schema::create('device_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mobile_device_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->constrained()->restrictOnDelete();
            $table->timestamp('assigned_from');
            $table->timestamp('assigned_to')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['mobile_device_id', 'assigned_from']);
            $table->index(['sales_representative_id', 'assigned_from']);
        });

        Schema::create('daily_sales_sessions', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('sales_representative_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_route_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('session_date');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('opening_odometer_km')->nullable();
            $table->unsignedInteger('closing_odometer_km')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->unique(['sales_representative_id', 'session_date']);
            $table->index(['session_date', 'status']);
        });

        Schema::create('sync_batches', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('mobile_device_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->char('client_batch_id', 26);
            $table->string('app_version', 30)->nullable();
            $table->string('status', 30)->default('received');
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('processed_items')->default(0);
            $table->unsignedInteger('duplicate_items')->default(0);
            $table->unsignedInteger('failed_items')->default(0);
            $table->timestamp('received_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['mobile_device_id', 'client_batch_id']);
            $table->index(['mobile_device_id', 'received_at']);
        });

        Schema::create('sync_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('mobile_device_id')->constrained()->restrictOnDelete();
            $table->char('client_transaction_id', 26)->unique();
            $table->string('transaction_type', 40);
            $table->timestamp('client_created_at')->nullable();
            $table->json('payload');
            $table->char('payload_hash', 64);
            $table->string('status', 20)->default('pending');
            $table->string('server_entity_type', 60)->nullable();
            $table->unsignedBigInteger('server_entity_id')->nullable();
            $table->string('server_reference', 60)->nullable();
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 1000)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['sync_batch_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('sync_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_transaction_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt');
            $table->string('error_code', 60);
            $table->string('error_message', 1000);
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('gps_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mobile_device_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('daily_sales_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sync_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->char('client_point_id', 26);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy_meters', 8, 2)->nullable();
            $table->decimal('speed_mps', 7, 2)->nullable();
            $table->unsignedSmallInteger('heading_degrees')->nullable();
            $table->string('event_type', 20)->default('track');
            $table->timestamp('recorded_at');
            $table->timestamp('received_at')->useCurrent();

            $table->unique(['mobile_device_id', 'client_point_id']);
            $table->index(['sales_representative_id', 'recorded_at']);
            $table->index(['vehicle_id', 'recorded_at']);
            $table->index('recorded_at');
        });
        DatabaseGuards::addCheck('gps_locations', 'chk_gps_locations_coordinates', 'latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180');
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_locations');
        Schema::dropIfExists('sync_errors');
        Schema::dropIfExists('sync_transactions');
        Schema::dropIfExists('sync_batches');
        Schema::dropIfExists('daily_sales_sessions');
        Schema::dropIfExists('device_assignments');
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mobile_device_id');
        });
        Schema::dropIfExists('mobile_devices');
    }
};
