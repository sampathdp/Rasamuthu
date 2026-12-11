<?php

namespace App\Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $next_number
 * @property int $padding
 */
class DocumentSequence extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['next_number' => 'integer', 'padding' => 'integer'];
    }
}
