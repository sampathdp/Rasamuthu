<?php

namespace App\Modules\Representatives\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sales route (territory). Which representative works it on which weekday lives in
 * sales_route_schedules; which customers it visits, in which order, lives in
 * customer_route_assignments.
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property string $code
 * @property string $name
 * @property string|null $area
 * @property string|null $description
 * @property bool $is_active
 */
class SalesRoute extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<SalesRouteSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(SalesRouteSchedule::class);
    }

    /** @return HasMany<CustomerRouteAssignment, $this> */
    public function customerAssignments(): HasMany
    {
        return $this->hasMany(CustomerRouteAssignment::class);
    }

    /** @return HasMany<CustomerRouteAssignment, $this> */
    public function openCustomerAssignments(): HasMany
    {
        return $this->hasMany(CustomerRouteAssignment::class)->whereNull('assigned_to');
    }

    /** @return HasMany<Customer, $this> */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }
}
