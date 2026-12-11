<?php

namespace App\Modules\Core\Models\Concerns;

use Illuminate\Support\Str;

/**
 * Gives a model an externally exposed ULID (column "ulid") while the BIGINT primary key
 * stays internal. Route model binding resolves by ULID so sequential ids are never exposed.
 *
 * @property string $ulid
 */
trait HasPublicUlid
{
    public static function bootHasPublicUlid(): void
    {
        static::creating(function ($model): void {
            if (empty($model->ulid)) {
                $model->ulid = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
