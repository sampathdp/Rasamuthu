<?php

namespace Database\Factories;

use App\Modules\Core\Models\Branch;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Warehouse>
 */
class WarehouseFactory extends Factory
{
    protected $model = Warehouse::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'branch_id' => Branch::factory(),
            'code' => 'WH'.Str::upper(Str::random(6)),
            'name' => 'Test warehouse '.fake()->word(),
            'warehouse_type' => WarehouseType::FinishedGoods,
            'allow_negative_stock' => false,
            'is_sellable_stock' => true,
            'is_active' => true,
        ];
    }
}
