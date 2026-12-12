<?php

namespace App\Modules\Core\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;

/**
 * Field-level rule for cost and valuation data (standard cost, average unit cost, stock value,
 * movement and adjustment costs). Only users holding "inventory.costs.view" receive these
 * fields; everybody else, notably the sales representative role, gets responses without them.
 * The fields are omitted server-side, never merely hidden by a client.
 */
final class CostVisibility
{
    public const PERMISSION = 'inventory.costs.view';

    public static function allows(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->hasPermission(self::PERMISSION);
    }
}
