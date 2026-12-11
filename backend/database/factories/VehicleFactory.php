<?php

namespace Database\Factories;

use App\Modules\Core\Models\Branch;
use App\Modules\Vehicles\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Vehicle>
 */
class VehicleFactory extends Factory
{
    protected $model = Vehicle::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'branch_id' => Branch::factory(),
            'code' => 'V'.Str::upper(Str::random(6)),
            'registration_number' => Str::upper(Str::random(3)).'-'.fake()->unique()->numerify('####'),
            'vehicle_type' => 'lorry',
            'ownership' => 'owned',
            'status' => 'active',
        ];
    }
}
