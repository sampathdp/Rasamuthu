<?php

namespace App\Modules\Suppliers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Billing or delivery address owned by a supplier (deleted with the supplier).
 *
 * @property string $address_type
 * @property bool $is_default
 */
class SupplierAddress extends Model
{
    public const TYPES = ['billing', 'delivery'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
