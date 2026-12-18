<?php

namespace App\Modules\Core\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A file stored on a private disk and linked to any record, e.g. the photo of a bank deposit slip.
 *
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size_bytes
 */
class Attachment extends Model
{
    use HasPublicUlid, SoftDeletes;

    protected $guarded = ['id'];

    /** @return MorphTo<Model, $this> */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }
}
