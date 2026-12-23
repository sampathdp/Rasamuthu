<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;

/**
 * Saves the position the phone read while standing at the customer (asked for when billing a
 * customer that has no saved location). Only the coordinates change.
 */
class CustomerLocationSyncHandler implements SyncHandler
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly CustomerVisibility $visibility,
    ) {}

    public function type(): string
    {
        return 'customer_location';
    }

    public function requiredPermission(): string
    {
        return 'master_data.customers.update';
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'string', 'size:26'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $customer = Customer::query()->where('ulid', $payload['customer_id'])->firstOrFail();
        if (! $this->visibility->canSee($context->user, $customer)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        $this->customers->update($customer, [
            'latitude' => $payload['latitude'],
            'longitude' => $payload['longitude'],
        ]);

        return new SyncResult('customer_location', (int) $customer->id, $customer->code, $customer->ulid);
    }
}
