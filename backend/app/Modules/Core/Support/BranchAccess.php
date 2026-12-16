<?php

namespace App\Modules\Core\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Which branch the signed-in user is limited to. Null means every branch: unlocked users,
 * super administrators, the console and queued jobs.
 */
final class BranchAccess
{
    /** Permissions that act on the whole business, which a locked user never has. */
    public const GROUP_PERMISSIONS = [
        'users.view', 'users.manage', 'roles.view', 'roles.manage', 'settings.manage', 'audit.view',
        'accounting.accounts.manage', 'accounting.periods.manage', 'inventory.reconcile',
        'tax.manage', 'tax.rates.approve', 'mobile.devices.manage',
    ];

    public static function lockedBranchId(): ?int
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->isBranchLocked() || $user->isSuperAdministrator()) {
            return null;
        }

        // A locked user without a branch sees nothing rather than everything.
        return (int) $user->default_branch_id;
    }
}
