<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks every API call except the self-service auth routes (me, logout, change-password)
 * while the user still holds a password set by an administrator (new account or reset).
 * The user must choose their own password first; changing it clears the flag.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->must_change_password) {
            throw new BusinessRuleException('PASSWORD_CHANGE_REQUIRED', 'Your password was set by an administrator. Choose a new password before you continue.', status: 403);
        }

        return $next($request);
    }
}
