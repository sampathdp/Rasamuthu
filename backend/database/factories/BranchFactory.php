<?php

namespace Database\Factories;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ulid' => (string) Str::ulid(),
            'company_id' => fn (): int => Company::query()->value('id') ?? Company::query()->create([
                'ulid' => (string) Str::ulid(),
                'code' => 'TEST',
                'legal_name' => 'Test Company (Private) Limited',
                'base_currency_code' => 'LKR',
            ])->id,
            'code' => 'BR'.Str::upper(Str::random(5)),
            'name' => fake()->city().' Branch',
            'is_head_office' => false,
            'is_active' => true,
        ];
    }
}
