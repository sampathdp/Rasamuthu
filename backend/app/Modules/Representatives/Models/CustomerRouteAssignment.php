<?php

namespace App\Modules\Representatives\Models;

use App\Modules\Core\Models\Concerns\VisibleThroughBranch;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One period during which a customer belonged to a route, with its visit order. The open
 * assignment has assigned_to = null; closed rows are the assignment history.
 *
 * @property int $id
 * @property int $customer_id
 * @property int $sales_route_id
 * @property int|null $previous_sales_route_id
 * @property int $visit_sequence
 * @property Carbon $assigned_from
 * @property Carbon|null $assigned_to
 * @property int|null $assigned_by
 * @property int|null $ended_by
 * @property string|null $end_reason
 */
class CustomerRouteAssignment extends Model
{
    use VisibleThroughBranch;

    public function branchParent(): string
    {
        return 'customer';
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['assigned_from' => 'datetime', 'assigned_to' => 'datetime', 'visit_sequence' => 'integer'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** @return BelongsTo<SalesRoute, $this> */
    public function salesRoute(): BelongsTo
    {
        return $this->belongsTo(SalesRoute::class);
    }

    /** @return BelongsTo<SalesRoute, $this> */
    public function previousSalesRoute(): BelongsTo
    {
        return $this->belongsTo(SalesRoute::class, 'previous_sales_route_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }
}
