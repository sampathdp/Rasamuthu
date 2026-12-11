<?php

namespace App\Modules\AccessControl\Providers;

use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Bridges RBAC permissions into Laravel's Gate so routes can use "can:<permission>" and
 * services can use Gate::authorize(). Inactive users are denied everything.
 */
class AccessControlServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PermissionResolver::class);
    }

    public function boot(): void
    {
        Gate::before(function (User $user, string $ability): ?bool {
            if ($user->status !== UserStatus::Active) {
                return false;
            }

            if (str_contains($ability, '.')) {
                return $user->hasPermission($ability);
            }

            return null;
        });
    }
}
