<?php

namespace App\Modules\Identity\Services;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UserService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly PermissionResolver $permissionResolver,
    ) {}

    /**
     * @param  array{name: string, username: string, email?: string|null, phone?: string|null, password: string, default_branch_id?: int|null, roles?: list<string>}  $data
     */
    public function create(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $user = new User([
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'default_branch_id' => $data['default_branch_id'] ?? null,
                'branch_locked' => $data['branch_locked'] ?? false,
                'status' => UserStatus::Active,
            ]);
            $this->assertLockHasBranch($user);
            $user->forceFill([
                'password' => $data['password'],
                'must_change_password' => true,
                'password_changed_at' => now(),
            ])->save();

            $this->auditLogger->record('user_created', 'identity', $user, newValues: $user->only(['name', 'username', 'email', 'phone', 'default_branch_id', 'branch_locked']));

            if (! empty($data['roles'])) {
                $this->syncRoles($user, $data['roles']);
            }

            return $user;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, array $data): User
    {
        $this->guardProtectedUser($user);
        $actor = Auth::user();
        if ($actor instanceof User && $actor->is($user) && isset($data['status']) && (string) $data['status'] !== $user->status->value) {
            throw new BusinessRuleException('CANNOT_CHANGE_OWN_STATUS', 'You cannot change the status of your own account.');
        }

        return DB::transaction(function () use ($user, $data): User {
            $user->fill($data);
            $this->assertLockHasBranch($user);
            if ($user->isDirty()) {
                $this->auditLogger->recordModelChanges('user_updated', 'identity', $user);
                $user->save();
            }
            if ($user->wasChanged('status') && $user->status !== UserStatus::Active) {
                $user->tokens()->delete();
            }

            return $user;
        });
    }

    private function assertLockHasBranch(User $user): void
    {
        if ($user->isBranchLocked() && $user->default_branch_id === null) {
            throw new BusinessRuleException('BRANCH_REQUIRED', 'Choose the default branch of a user who is limited to one branch.');
        }
    }

    /**
     * @param  list<string>  $roleCodes
     */
    public function syncRoles(User $user, array $roleCodes): void
    {
        $this->guardProtectedUser($user);

        $roles = Role::query()->whereIn('code', $roleCodes)->get();
        if ($roles->count() !== count(array_unique($roleCodes))) {
            throw new BusinessRuleException('UNKNOWN_ROLE', 'One or more roles do not exist.');
        }

        $actor = Auth::user();
        if ($roles->contains('code', Role::SUPER_ADMINISTRATOR) && ! ($actor instanceof User && $actor->isSuperAdministrator())) {
            throw new BusinessRuleException('FORBIDDEN_ROLE_ASSIGNMENT', 'Only a super administrator can grant the super administrator role.', status: 403);
        }

        DB::transaction(function () use ($user, $roles): void {
            $before = $user->roles()->pluck('code')->sort()->values()->all();
            $user->roles()->syncWithPivotValues($roles->pluck('id')->all(), ['assigned_by' => Auth::id()]);
            $after = $roles->pluck('code')->sort()->values()->all();

            $this->auditLogger->record('user_roles_changed', 'access_control', $user, ['roles' => $before], ['roles' => $after]);
        });

        $this->permissionResolver->flush();
    }

    public function resetPassword(User $user, string $temporaryPassword): void
    {
        $this->guardProtectedUser($user);

        DB::transaction(function () use ($user, $temporaryPassword): void {
            $user->forceFill([
                'password' => $temporaryPassword,
                'must_change_password' => true,
                'password_changed_at' => now(),
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
            $user->tokens()->delete();

            $this->auditLogger->record('password_reset_by_admin', 'identity', $user, description: 'Temporary password issued; all sessions revoked');
        });
    }

    /**
     * Only a super administrator may change a super administrator's account, roles or password;
     * otherwise users.manage or roles.manage would be enough to take over the highest account.
     * Console callers (no authenticated user) are trusted.
     */
    private function guardProtectedUser(User $user): void
    {
        $actor = Auth::user();
        if ($actor instanceof User && ! $actor->isSuperAdministrator() && $user->isSuperAdministrator()) {
            throw new BusinessRuleException('PROTECTED_USER', 'Only a super administrator can change a super administrator account.', status: 403);
        }
    }
}
