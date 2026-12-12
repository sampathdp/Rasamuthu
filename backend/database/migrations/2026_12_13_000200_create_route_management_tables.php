<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Route management: visiting-day schedules (route + day + representative + vehicle) and the
 * customer-to-route assignment history with visit sequence.
 *
 * customers.sales_route_id stays the "current route" pointer for backward compatibility; the
 * service keeps it equal to the open row in customer_route_assignments. Rows of both new tables
 * are never deleted: schedules and assignments are ended, so the history survives route changes.
 *
 * No customer coordinates are added or required.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_routes', function (Blueprint $table) {
            $table->string('area', 150)->nullable()->after('name');
            $table->foreignId('created_by')->nullable()->after('is_active')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->restrictOnDelete();
            $table->index('is_active');
        });

        Schema::create('sales_route_schedules', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('sales_route_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->foreignId('sales_representative_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['sales_route_id', 'day_of_week'], 'idx_route_schedules_route_day');
            $table->index(['sales_representative_id', 'day_of_week'], 'idx_route_schedules_rep_day');
            $table->index(['vehicle_id', 'day_of_week'], 'idx_route_schedules_vehicle_day');
        });
        DatabaseGuards::addCheck('sales_route_schedules', 'chk_sales_route_schedules_values',
            'day_of_week BETWEEN 1 AND 7 AND (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('customer_route_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_route_id')->constrained()->restrictOnDelete();
            $table->foreignId('previous_sales_route_id')->nullable()->constrained('sales_routes')->restrictOnDelete();
            $table->unsignedSmallInteger('visit_sequence');
            $table->timestamp('assigned_from');
            $table->timestamp('assigned_to')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('end_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['sales_route_id', 'assigned_to', 'visit_sequence'], 'idx_customer_route_open_sequence');
            $table->index(['customer_id', 'assigned_to'], 'idx_customer_route_customer_open');
        });
        DatabaseGuards::addCheck('customer_route_assignments', 'chk_customer_route_assignments_dates',
            'assigned_to IS NULL OR assigned_to >= assigned_from');

        $this->backfillCurrentAssignments();
    }

    /**
     * Existing customers.sales_route_id values become open assignments, sequenced by customer code.
     */
    private function backfillCurrentAssignments(): void
    {
        $now = now();
        $sequence = [];
        DB::table('customers')->whereNotNull('sales_route_id')->whereNull('deleted_at')
            ->orderBy('sales_route_id')->orderBy('code')
            ->select(['id', 'sales_route_id'])
            ->chunk(500, function ($customers) use (&$sequence, $now): void {
                $rows = [];
                foreach ($customers as $customer) {
                    $sequence[$customer->sales_route_id] = ($sequence[$customer->sales_route_id] ?? 0) + 1;
                    $rows[] = [
                        'customer_id' => $customer->id, 'sales_route_id' => $customer->sales_route_id,
                        'visit_sequence' => $sequence[$customer->sales_route_id], 'assigned_from' => $now,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                DB::table('customer_route_assignments')->insert($rows);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_route_assignments');
        Schema::dropIfExists('sales_route_schedules');
        Schema::table('sales_routes', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->dropConstrainedForeignId('updated_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('area');
        });
    }
};
