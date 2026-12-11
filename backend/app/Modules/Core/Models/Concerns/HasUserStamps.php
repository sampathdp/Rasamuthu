<?php

namespace App\Modules\Core\Models\Concerns;

use Illuminate\Support\Facades\Auth;

/**
 * Fills created_by / updated_by from the authenticated user.
 */
trait HasUserStamps
{
    public static function bootHasUserStamps(): void
    {
        static::creating(function ($model): void {
            $userId = Auth::id();
            if ($userId !== null) {
                $model->created_by ??= $userId;
                $model->updated_by ??= $userId;
            }
        });

        static::updating(function ($model): void {
            $userId = Auth::id();
            if ($userId !== null) {
                $model->updated_by = $userId;
            }
        });
    }
}
