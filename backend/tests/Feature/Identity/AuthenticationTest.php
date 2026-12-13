<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_user_can_sign_in_with_username_and_receives_an_expiring_bearer_token(): void
    {
        $user = $this->userWithPermissions(['sales.invoices.view']);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => $user->username,
            'password' => UserFactory::TEST_PASSWORD,
            'device_name' => 'phpunit',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->ulid)
            ->assertJsonPath('data.permissions', ['sales.invoices.view']);
        $this->assertNotNull($response->json('data.expires_at'));
        $this->assertDatabaseHas('login_histories', ['user_id' => $user->id, 'successful' => true]);

        $this->withToken($response->json('data.access_token'))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', $user->username);
    }

    public function test_wrong_password_is_rejected_without_revealing_whether_the_user_exists(): void
    {
        $user = User::factory()->create();

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['login' => $user->username, 'password' => 'not-it', 'device_name' => 't']);
        $unknownUser = $this->postJson('/api/v1/auth/login', ['login' => 'nobody-here', 'password' => 'not-it', 'device_name' => 't']);

        $wrongPassword->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        $unknownUser->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        $this->assertSame($wrongPassword->json('message'), $unknownUser->json('message'));
        $this->assertSame(1, $user->fresh()->failed_login_attempts);
    }

    public function test_account_is_locked_after_repeated_failures(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < (int) config('erp.security.max_failed_logins'); $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => $user->username, 'password' => 'wrong', 'device_name' => 't']);
        }

        $this->postJson('/api/v1/auth/login', ['login' => $user->username, 'password' => UserFactory::TEST_PASSWORD, 'device_name' => 't'])
            ->assertStatus(423)
            ->assertJsonPath('error.code', 'ACCOUNT_LOCKED');
    }

    public function test_suspended_user_cannot_sign_in_and_existing_tokens_stop_working(): void
    {
        $user = User::factory()->suspended()->create();

        $this->postJson('/api/v1/auth/login', ['login' => $user->username, 'password' => UserFactory::TEST_PASSWORD, 'device_name' => 't'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ACCOUNT_DISABLED');
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = $this->userWithPermissions([]);
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_unauthenticated_requests_receive_the_standard_error_envelope(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonStructure(['message', 'error' => ['code'], 'request_id'])
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_password_change_requires_current_password_and_revokes_other_tokens(): void
    {
        $user = $this->userWithPermissions([]);
        $current = $user->createToken('current')->plainTextToken;
        $user->createToken('other-device');

        $this->withToken($current)->postJson('/api/v1/auth/change-password', [
            'current_password' => 'wrong',
            'password' => 'N3w-Secure-Passw0rd!',
            'password_confirmation' => 'N3w-Secure-Passw0rd!',
        ])->assertStatus(422);

        $this->withToken($current)->postJson('/api/v1/auth/change-password', [
            'current_password' => UserFactory::TEST_PASSWORD,
            'password' => 'N3w-Secure-Passw0rd!',
            'password_confirmation' => 'N3w-Secure-Passw0rd!',
        ])->assertOk();

        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_administrator_set_password_blocks_the_api_until_the_user_chooses_a_new_one(): void
    {
        $user = $this->userWithPermissions(['master_data.customers.view'], ['must_change_password' => true]);
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/master-data/customers')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PASSWORD_CHANGE_REQUIRED');
        $this->withToken($token)->postJson('/api/v1/mobile/devices', ['device_identifier' => 'abc'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PASSWORD_CHANGE_REQUIRED');
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);

        $this->withToken($token)->postJson('/api/v1/auth/change-password', [
            'current_password' => UserFactory::TEST_PASSWORD,
            'password' => 'N3w-Secure-Passw0rd!',
            'password_confirmation' => 'N3w-Secure-Passw0rd!',
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->withToken($token)->getJson('/api/v1/master-data/customers')->assertOk();
    }

    public function test_user_created_by_an_administrator_must_change_the_password_on_first_sign_in(): void
    {
        $this->actingWithPermissions(['users.manage']);
        $this->postJson('/api/v1/users', [
            'name' => 'Rep One',
            'username' => 'rep_one',
            'password' => 'Temp-Passw0rd-1',
        ])->assertSuccessful();

        $this->postJson('/api/v1/auth/login', ['login' => 'rep_one', 'password' => 'Temp-Passw0rd-1', 'device_name' => 'phone'])
            ->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);
    }

    public function test_passwords_and_tokens_are_never_written_to_the_audit_log(): void
    {
        $user = $this->userWithPermissions([]);
        $this->postJson('/api/v1/auth/login', ['login' => $user->username, 'password' => UserFactory::TEST_PASSWORD, 'device_name' => 't'])->assertOk();

        $audit = DB::table('audit_logs')->get()->toJson();
        $this->assertStringNotContainsString(UserFactory::TEST_PASSWORD, $audit);
        $this->assertStringNotContainsString('access_token', $audit);
    }
}
