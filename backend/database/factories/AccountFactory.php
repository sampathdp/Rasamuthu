<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Requires ReferenceDataSeeder (account groups) to have run.
 *
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    protected $model = Account::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return $this->forGroup('6500') + [
            'ulid' => (string) Str::ulid(),
            'code' => (string) fake()->unique()->numberBetween(70000, 99999),
            'name' => 'Test '.fake()->words(2, true),
            'currency_code' => 'LKR',
            'is_control_account' => false,
            'allow_manual_entries' => true,
            'is_system' => false,
            'is_active' => true,
        ];
    }

    public function inGroup(string $groupCode): static
    {
        return $this->state(fn (): array => $this->forGroup($groupCode));
    }

    public function control(): static
    {
        return $this->state(fn (): array => ['is_control_account' => true, 'allow_manual_entries' => false]);
    }

    /**
     * @return array{account_group_id: int, account_category_id: int}
     */
    private function forGroup(string $groupCode): array
    {
        $group = DB::table('account_groups')->where('code', $groupCode)->first(['id', 'account_category_id']);

        return ['account_group_id' => (int) $group->id, 'account_category_id' => (int) $group->account_category_id];
    }
}
