<?php

namespace App\Modules\AccessControl\Services;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Core\Support\BranchAccess;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a user's effective permissions (union of all role permissions).
 *
 * Results are cached per user under a global version number; any role, permission or
 * user-role change calls flush(), which bumps the version and invalidates every entry.
 */
class PermissionResolver
{
    private const VERSION_KEY = 'access_control:version';

    /** @var array<int, array{super: bool, permissions: array<string, true>}> */
    private array $memo = [];

    public function userHasPermission(User $user, string $permission): bool
    {
        $resolved = $this->resolve($user);
        if (! $resolved['super'] && $user->isBranchLocked() && in_array($permission, BranchAccess::GROUP_PERMISSIONS, true)) {
            return false;
        }

        return $resolved['super'] || isset($resolved['permissions'][$permission]);
    }

    public function isSuperAdministrator(User $user): bool
    {
        return $this->resolve($user)['super'];
    }

    /**
     * @return list<string>
     */
    public function permissionsFor(User $user): array
    {
        $permissions = array_keys($this->resolve($user)['permissions']);

        return $user->isBranchLocked() ? array_values(array_diff($permissions, BranchAccess::GROUP_PERMISSIONS)) : $permissions;
    }

    public function flush(): void
    {
        $this->memo = [];
        Cache::forever(self::VERSION_KEY, (int) Cache::get(self::VERSION_KEY, 0) + 1);
    }

    /**
     * @return array{super: bool, permissions: array<string, true>}
     */
    private function resolve(User $user): array
    {
        $userId = (int) $user->getKey();
        if (isset($this->memo[$userId])) {
            return $this->memo[$userId];
        }

        $version = (int) Cache::get(self::VERSION_KEY, 0);

        return $this->memo[$userId] = Cache::remember(
            "access_control:v{$version}:user:{$userId}",
            now()->addMinutes(30),
            function () use ($userId): array {
                $roleCodes = DB::table('role_user')
                    ->join('roles', 'roles.id', '=', 'role_user.role_id')
                    ->where('role_user.user_id', $userId)
                    ->pluck('roles.code')
                    ->all();

                $permissions = DB::table('role_user')
                    ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
                    ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                    ->where('role_user.user_id', $userId)
                    ->distinct()
                    ->pluck('permissions.code')
                    ->all();

                return [
                    'super' => in_array(Role::SUPER_ADMINISTRATOR, $roleCodes, true),
                    'permissions' => array_fill_keys($permissions, true),
                ];
            },
        );
    }
}
