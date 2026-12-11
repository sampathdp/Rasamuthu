<?php

namespace Database\Factories;

use App\Modules\Core\Models\Branch;
use App\Modules\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'code' => 'C'.Str::upper(Str::random(8)),
            'name' => fake()->company(),
            'branch_id' => Branch::factory(),
            'is_credit_allowed' => false,
            'credit_limit' => '0.00',
            'credit_days' => 0,
            'status' => 'active',
        ];
    }

    public function withCredit(string $limit = '100000.00', int $days = 30): static
    {
        return $this->state(fn (): array => ['is_credit_allowed' => true, 'credit_limit' => $limit, 'credit_days' => $days]);
    }
}
