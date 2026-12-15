<?php

namespace Tests\Concerns;

use App\Modules\Identity\Models\User;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Vehicles\Services\VehicleService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Requires BuildsErpFixtures.
 */
trait BuildsMasterDataFixtures
{
    protected function publicId(string $table, string $code): string
    {
        return (string) DB::table($table)->where('code', $code)->value('ulid');
    }

    protected function category(array $attributes = []): ProductCategory
    {
        return ProductCategory::query()->create($attributes + [
            'code' => 'CAT'.Str::upper(Str::random(5)),
            'name' => 'Category '.Str::random(4),
            'is_active' => true,
        ]);
    }

    protected function representative(array $attributes = []): SalesRepresentative
    {
        return SalesRepresentative::factory()->create($attributes + ['branch_id' => $this->branch->id]);
    }

    protected function representativeUser(array $permissions): User
    {
        $user = $this->userWithPermissions($permissions);
        $this->representative(['user_id' => $user->id]);

        return $user;
    }

    /**
     * Gives the user's representative a vehicle (with its own stock warehouse) and returns that warehouse.
     */
    protected function assignVehicleTo(User $user): Warehouse
    {
        $vehicle = $this->vehicle();
        $warehouse = app(VehicleService::class)->ensureWarehouse($vehicle);
        app(VehicleService::class)->assign($vehicle, ['sales_representative_id' => (int) DB::table('sales_representatives')->where('user_id', $user->id)->value('id')]);

        return $warehouse;
    }

    protected function vehicle(array $attributes = []): Vehicle
    {
        return Vehicle::factory()->create($attributes + ['branch_id' => $this->branch->id]);
    }

    protected function salesRouteId(string $code = 'R01'): int
    {
        return (int) (DB::table('sales_routes')->where('code', $code)->value('id') ?? DB::table('sales_routes')->insertGetId([
            'ulid' => (string) Str::ulid(), 'branch_id' => $this->branch->id, 'code' => $code, 'name' => "Route {$code}",
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    protected function assertAudited(string $event, ?int $auditableId = null): object
    {
        $row = DB::table('audit_logs')->where('event', $event)
            ->when($auditableId !== null, fn ($query) => $query->where('auditable_id', $auditableId))
            ->latest('id')->first();
        $this->assertNotNull($row, "Audit event {$event} was not recorded.");

        return $row;
    }
}
