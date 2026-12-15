<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Production entries: a simple record of finished or semi-finished goods made, received into a
 * warehouse as production_receipt stock movements. It is the output half of the Phase 2
 * manufacturing design (docs/future/PHASE2_MANUFACTURING_DESIGN.md); production orders, BOMs and
 * material issues will later create the same entries. Materials consumed are not linked yet.
 *
 * Also adds the production.* permissions. On an existing database they are granted to the
 * administrator, accountant and storekeeper roles; a fresh database takes them from
 * PermissionRegistry through AccessControlSeeder.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'production.view' => 'View production entries',
        'production.create' => 'Create production entries',
        'production.post' => 'Post production entries to stock and the ledger',
    ];

    private const ROLE_GRANTS = [
        'administrator' => ['production.view', 'production.create', 'production.post'],
        'accountant' => ['production.view', 'production.create', 'production.post'],
        'storekeeper' => ['production.view', 'production.create'],
        'viewer' => ['production.view'],
    ];

    public function up(): void
    {
        Schema::create('production_entries', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('entry_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->date('production_date');
            $table->string('batch_reference', 60)->nullable();
            $table->string('status', 20)->default('draft');
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->string('notes', 1000)->nullable();
            $table->postingStamps();
            $table->reversalStamps();
            $table->userStamps();
            $table->timestamps();

            $table->index(['status', 'production_date']);
            $table->index(['warehouse_id', 'production_date']);
        });

        Schema::create('production_entry_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_entry_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->quantity('quantity');
            $table->conversionFactor();
            $table->quantity('base_quantity');
            $table->unitCost('unit_cost');
            $table->decimal('total_cost', 20, 4)->default(0);
            $table->timestamps();

            $table->unique(['production_entry_id', 'line_number'], 'uq_production_entry_items_line');
            $table->index('product_id');
        });

        $this->addPermissions();
    }

    public function down(): void
    {
        foreach (array_keys(self::PERMISSIONS) as $code) {
            $id = DB::table('permissions')->where('code', $code)->value('id');
            if ($id !== null) {
                DB::table('permission_role')->where('permission_id', $id)->delete();
                DB::table('permissions')->where('id', $id)->delete();
            }
        }

        Schema::dropIfExists('production_entry_items');
        Schema::dropIfExists('production_entries');
    }

    private function addPermissions(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();
        foreach (self::PERMISSIONS as $code => $description) {
            DB::table('permissions')->insertOrIgnore([
                'code' => $code, 'module' => 'production', 'action' => explode('.', $code)[1], 'description' => $description,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach (self::ROLE_GRANTS as $roleCode => $codes) {
            $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
            if ($roleId === null) {
                continue;
            }
            foreach ($codes as $code) {
                $permissionId = DB::table('permissions')->where('code', $code)->value('id');
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => $now]);
            }
        }
    }
};
