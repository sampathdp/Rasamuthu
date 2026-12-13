<?php

namespace Tests\Feature\Identity;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Identity\Models\User;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class UserListTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_search_matches_name_username_email_and_phone(): void
    {
        $byEmail = User::factory()->create(['name' => 'Kamal Perera', 'email' => 'kamal.findme@example.test']);
        $byPhone = User::factory()->create(['name' => 'Nimal Silva', 'phone' => '0771234567']);
        User::factory()->create(['name' => 'Sunil Fernando']);
        $this->actingWithPermissions(['users.view']);

        $this->getJson('/api/v1/users?search=findme')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $byEmail->ulid);
        $this->getJson('/api/v1/users?search=0771234567')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $byPhone->ulid);
    }

    public function test_like_wildcards_in_the_search_term_match_literally(): void
    {
        User::factory()->create(['name' => 'Ordinary User']);
        $this->actingWithPermissions(['users.view']);

        $this->getJson('/api/v1/users?search=%25')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_users_can_be_filtered_by_role_code(): void
    {
        $role = Role::query()->create(['code' => 'list_filter_test', 'name' => 'List filter test']);
        $member = User::factory()->create();
        $member->roles()->attach($role->id);
        User::factory()->create();
        $this->actingWithPermissions(['users.view']);

        $this->getJson('/api/v1/users?role=list_filter_test')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->ulid);
    }

    public function test_an_unknown_sort_column_is_rejected(): void
    {
        $this->actingWithPermissions(['users.view']);

        $this->getJson('/api/v1/users?sort=password')->assertUnprocessable();
        $this->getJson('/api/v1/users?sort=-last_login_at')->assertOk();
    }
}
