<?php

namespace Database\Factories;

use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'code' => 'S'.Str::upper(Str::random(8)),
            'name' => fake()->company(),
            'credit_days' => 0,
            'status' => 'active',
        ];
    }
}
