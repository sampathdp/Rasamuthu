<?php

namespace App\Modules\MobileSync\Models;

use App\Modules\MobileSync\Enums\SyncItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property array<string, mixed>|null $payload
 * @property SyncItemStatus $status
 * @property Carbon|null $client_created_at
 * @property Carbon|null $processed_at
 * @property int $attempts
 */
class SyncTransaction extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => SyncItemStatus::class,
            'client_created_at' => 'datetime',
            'processed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
