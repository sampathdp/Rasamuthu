<?php

namespace Database\Factories;

use App\Modules\Core\Models\Branch;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalesRepresentative>
 */
class SalesRepresentativeFactory extends Factory
{
    protected $model = SalesRepresentative::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'branch_id' => Branch::factory(),
            'code' => 'R'.Str::upper(Str::random(6)),
            'name' => fake()->name(),
            'cash_holding_limit' => '0.00',
            'status' => 'active',
        ];
    }
}
