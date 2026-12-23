<?php

namespace App\Modules\MobileSync\Handlers;

use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\MasterData\Http\Requests\Concerns\HasPartyContactRules;
use App\Modules\MobileSync\Contracts\SyncHandler;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Creates a customer added on the phone, with its credit terms and opening balance, all or
 * nothing. The phone chooses the public id ("id"), so invoices and collections made for the
 * customer before it is synchronised already carry the right reference. The code is assigned
 * by the server.
 */
class CustomerSyncHandler implements SyncHandler
{
    use HasPartyContactRules, ResolvesPublicIds;

    public function __construct(
        private readonly CustomerService $customers,
        private readonly CustomerVisibility $visibility,
        private readonly CustomerOpeningBalanceService $openingBalances,
    ) {}

    public function type(): string
    {
        return 'customer';
    }

    public function requiredPermission(): string
    {
        return 'master_data.customers.create';
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'string', 'ulid', Rule::unique('customers', 'ulid')],
            'name' => ['required', 'string', 'max:200'],
            'business_name' => ['nullable', 'string', 'max:200'],
            'branch_id' => ['required', ...$this->publicIdRule('branches', 'is_active')],
            'sales_route_id' => ['nullable', ...$this->publicIdRule('sales_routes', 'is_active')],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'vat_registration_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
            ...Arr::where($this->partyContactRules(), fn (mixed $rules, string $key): bool => str_starts_with($key, 'addresses')),
            // Present only for a credit customer.
            'credit' => ['nullable', 'array'],
            'credit.credit_limit' => ['required_with:credit', 'decimal:0,2', 'min:0', 'max:9999999999999999.99'],
            'credit.credit_days' => ['required_with:credit', 'integer', 'min:0', 'max:65535'],
            // Signed, as in StoreCustomerOpeningBalanceRequest.
            'opening_balance' => ['nullable', 'array'],
            'opening_balance.amount' => ['required_with:opening_balance', 'decimal:0,2', 'between:-9999999999999999.99,9999999999999999.99'],
            'opening_balance.date' => ['required_with:opening_balance', 'date_format:Y-m-d', 'before_or_equal:'.BusinessClock::todayString()],
        ];
    }

    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult
    {
        $credit = $payload['credit'] ?? null;
        $opening = $payload['opening_balance'] ?? null;
        if ($credit !== null && ! $context->user->hasPermission('master_data.customers.manage_credit')) {
            throw new BusinessRuleException('FORBIDDEN', 'You are not allowed to set credit terms.', status: 403);
        }
        if ($opening !== null && ! $context->user->hasPermission('master_data.customers.manage_opening_balance')) {
            throw new BusinessRuleException('FORBIDDEN', 'You are not allowed to set an opening balance.', status: 403);
        }

        $data = $this->resolvePublicIds(Arr::except($payload, ['id', 'credit', 'opening_balance']), [
            'branch_id' => ['branches', 'branch_id'],
            'sales_route_id' => ['sales_routes', 'sales_route_id'],
        ]);
        $data['ulid'] = $payload['id'];

        // The same rule as adding a customer online: a user limited to their own representative
        // always creates customers for that representative.
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($context->user);
        if ($ownRepresentativeId === 0) {
            throw new BusinessRuleException('FORBIDDEN', 'You can only maintain customers assigned to your own sales representative.', status: 403);
        }
        if ($ownRepresentativeId !== null) {
            $data['default_sales_representative_id'] = $ownRepresentativeId;
        }

        $customer = $this->customers->create($data);
        if ($credit !== null) {
            $customer = $this->customers->updateCredit($customer, [
                'is_credit_allowed' => true,
                'credit_limit' => (string) $credit['credit_limit'],
                'credit_days' => (int) $credit['credit_days'],
            ]);
        }
        if ($opening !== null) {
            $this->openingBalances->post($customer, (string) $opening['amount'], $opening['date']);
        }

        return new SyncResult('customer', (int) $customer->id, $customer->code, $customer->ulid);
    }
}
