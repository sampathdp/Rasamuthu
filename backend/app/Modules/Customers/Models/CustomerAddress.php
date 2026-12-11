<?php

namespace App\Modules\Customers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Billing or delivery address owned by a customer (deleted with the customer).
 *
 * @property string $address_type
 * @property bool $is_default
 */
class CustomerAddress extends Model
{
    public const TYPES = ['billing', 'delivery'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
