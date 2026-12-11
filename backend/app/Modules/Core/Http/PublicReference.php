<?php

namespace App\Modules\Core\Http;

use Illuminate\Database\Eloquent\Model;

/**
 * Compact representation of a referenced record in API resources: public ULID, code and
 * name. Internal integer ids are never included.
 */
final class PublicReference
{
    /**
     * @return array{id: string, code: string|null, name: string|null}|null
     */
    public static function of(?Model $model): ?array
    {
        if ($model === null) {
            return null;
        }

        return [
            'id' => (string) $model->getAttribute('ulid'),
            'code' => $model->getAttribute('code'),
            'name' => $model->getAttribute('name'),
        ];
    }
}
