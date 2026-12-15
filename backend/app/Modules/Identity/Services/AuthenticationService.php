<?php

namespace App\Modules\Identity\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\LoginHistory;
use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Enums\DeviceStatus;
use App\Modules\MobileSync\Models\MobileDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\NewAccessToken;

/**
 * Credential verification, account lockout, login history and API token issuance
 * (Laravel Sanctum personal access tokens for both the web SPA and the mobile app).
 */
class AuthenticationService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @return array{user: User, token: NewAccessToken}
     */
    public function login(string $login, string $password, string $deviceName, ?string $ipAddress, ?string $userAgent, ?string $deviceIdentifier = null): array
    {
        $user = User::query()
            ->where('username', $login)
            ->orWhere('email', $login)
            ->first();

        if ($user === null) {
            $this->recordAttempt(null, $login, false, 'unknown_user', $ipAddress, $userAgent, $deviceIdentifier);
            throw $this->invalidCredentials();
        }

        if ($user->isLocked()) {
            $this->recordAttempt($user, $login, false, 'locked', $ipAddress, $userAgent, $deviceIdentifier);
            throw new BusinessRuleException('ACCOUNT_LOCKED', 'This account is temporarily locked after repeated failed sign-in attempts.', status: 423);
        }

        if (! Hash::check($password, $user->password)) {
            $this->registerFailure($user);
            $this->recordAttempt($user, $login, false, 'invalid_password', $ipAddress, $userAgent, $deviceIdentifier);
            throw $this->invalidCredentials();
        }

        if (! $user->isActive()) {
            $this->recordAttempt($user, $login, false, 'inactive', $ipAddress, $userAgent, $deviceIdentifier);
            throw new BusinessRuleException('ACCOUNT_DISABLED', 'This account is not active.', status: 403);
        }

        return DB::transaction(function () use ($user, $login, $deviceName, $ipAddress, $userAgent, $deviceIdentifier): array {
            $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();

            $expiresAt = ($minutes = (int) config('sanctum.expiration')) > 0 ? now()->addMinutes($minutes) : null;
            $token = $user->createToken(mb_substr($deviceName, 0, 100), ['*'], $expiresAt);

            if ($deviceIdentifier !== null) {
                $device = MobileDevice::query()
                    ->where('device_identifier', $deviceIdentifier)
                    ->where('status', DeviceStatus::Active)
                    ->first();

                // One user, one mobile device: signing in on a device signs the user out of any other mobile device.
                $user->tokens()
                    ->whereNotNull('mobile_device_id')
                    ->when($device !== null, fn ($query) => $query->where('mobile_device_id', '!=', $device->id))
                    ->whereKeyNot($token->accessToken->getKey())
                    ->delete();

                if ($device !== null) {
                    $token->accessToken->forceFill(['mobile_device_id' => $device->id])->save();
                }
            }

            $this->recordAttempt($user, $login, true, null, $ipAddress, $userAgent, $deviceIdentifier);
            $this->auditLogger->record('login', 'identity', $user, description: "User {$user->username} signed in", userId: $user->id);

            return ['user' => $user, 'token' => $token];
        });
    }

    public function logout(User $user): void
    {
        // The API authenticates with bearer tokens only (no stateful SPA cookies), so the
        // current token is always a persisted personal access token.
        $user->currentAccessToken()->delete();

        $this->auditLogger->record('logout', 'identity', $user, description: "User {$user->username} signed out");
    }

    public function changePassword(User $user, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw new BusinessRuleException('INVALID_CURRENT_PASSWORD', 'The current password is incorrect.');
        }

        DB::transaction(function () use ($user, $newPassword): void {
            $user->forceFill([
                'password' => $newPassword,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ])->save();

            $currentTokenId = $user->currentAccessToken()->getKey();
            $user->tokens()->when($currentTokenId, fn ($query) => $query->whereKeyNot($currentTokenId))->delete();

            $this->auditLogger->record('password_changed', 'identity', $user, description: 'Password changed; other sessions revoked');
        });
    }

    private function registerFailure(User $user): void
    {
        $attempts = $user->failed_login_attempts + 1;
        $updates = ['failed_login_attempts' => $attempts];

        if ($attempts >= (int) config('erp.security.max_failed_logins')) {
            $updates['locked_until'] = now()->addMinutes((int) config('erp.security.lockout_minutes'));
            $updates['failed_login_attempts'] = 0;
        }

        $user->forceFill($updates)->save();
    }

    private function recordAttempt(?User $user, string $login, bool $successful, ?string $reason, ?string $ip, ?string $userAgent, ?string $deviceIdentifier): void
    {
        LoginHistory::query()->create([
            'user_id' => $user?->id,
            'username_attempted' => mb_substr($login, 0, 150),
            'successful' => $successful,
            'failure_reason' => $reason,
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 500) : null,
            'device_identifier' => $deviceIdentifier,
        ]);
    }

    private function invalidCredentials(): BusinessRuleException
    {
        return new BusinessRuleException('INVALID_CREDENTIALS', 'The username or password is incorrect.', status: 401);
    }
}
