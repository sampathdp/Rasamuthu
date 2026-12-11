<?php

namespace App\Modules\Tax\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An effective-dated rate of one tax type for one tax category. A rate is pending until it is
 * approved (approved_at); TaxCalculator only uses approved rates.
 *
 * @property string $ulid
 * @property int $tax_type_id
 * @property int $tax_category_id
 * @property string $rate
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string|null $legal_reference
 * @property string|null $notes
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $created_by
 */
class TaxRate extends Model
{
    use HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:4', 'effective_from' => 'date', 'effective_to' => 'date', 'approved_at' => 'datetime'];
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /** @return BelongsTo<TaxType, $this> */
    public function taxType(): BelongsTo
    {
        return $this->belongsTo(TaxType::class);
    }

    /** @return BelongsTo<TaxCategory, $this> */
    public function taxCategory(): BelongsTo
    {
        return $this->belongsTo(TaxCategory::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
