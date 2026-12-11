<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $ulid
 * @property int $due_days
 * @property bool $is_credit
 * @property bool $is_active
 */
class PaymentTerm extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_days' => 'integer', 'is_credit' => 'boolean', 'is_active' => 'boolean'];
    }
}
