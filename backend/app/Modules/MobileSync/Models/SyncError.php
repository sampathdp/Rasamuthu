<?php

namespace App\Modules\MobileSync\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed>|null $context
 */
class SyncError extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['context' => 'array'];
    }
}
