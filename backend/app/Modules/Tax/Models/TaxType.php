<?php

namespace App\Modules\Tax\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property string $applies_to sales|purchases|both
 * @property bool $is_recoverable
 * @property bool $is_compound
 * @property bool $is_active
 * @property int $calculation_order
 * @property int|null $output_account_id
 * @property int|null $input_account_id
 * @property int|null $expense_account_id
 */
class TaxType extends Model
{
    use HasPublicUlid;

    public const APPLIES_TO = ['sales', 'purchases', 'both'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_recoverable' => 'boolean', 'is_compound' => 'boolean', 'is_active' => 'boolean', 'calculation_order' => 'integer'];
    }

    /** @return HasMany<TaxRate, $this> */
    public function rates(): HasMany
    {
        return $this->hasMany(TaxRate::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function outputAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'output_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function inputAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'input_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }
}
