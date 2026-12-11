<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property bool $is_control_account
 * @property bool $allow_manual_entries
 * @property bool $is_system
 * @property bool $is_active
 */
#[UseFactory(AccountFactory::class)]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory, HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_control_account' => 'boolean',
            'allow_manual_entries' => 'boolean',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<AccountCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(AccountCategory::class, 'account_category_id');
    }

    /** @return BelongsTo<AccountGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AccountGroup::class, 'account_group_id');
    }
}
