<?php

use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Vehicles\Services\VehicleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every vehicle owns a stock account (a warehouse of type "vehicle"). Vehicles created before
 * that rule get theirs here; vehicles that already have one are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $service = app(VehicleService::class);

        Vehicle::query()->whereDoesntHave('warehouse')->orderBy('id')->each(function (Vehicle $vehicle) use ($service): void {
            DB::transaction(fn () => $service->ensureWarehouse($vehicle));
        });
    }

    public function down(): void
    {
        // Warehouses may already hold stock and history; nothing is removed.
    }
};
