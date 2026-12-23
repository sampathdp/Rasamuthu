<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Services\SpreadsheetImporter;
use App\Modules\Customers\Http\Requests\StoreCustomerOpeningBalanceRequest;
use App\Modules\Customers\Http\Requests\StoreCustomerRequest;
use App\Modules\Customers\Http\Requests\UpdateCustomerCreditRequest;
use App\Modules\Customers\Http\Requests\UpdateCustomerRequest;
use App\Modules\Customers\Http\Resources\CustomerResource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerImportService;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Enums\MasterDataStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Users without "master_data.customers.view_all" only reach customers of their own sales
 * representative; other customers answer 404 as if they did not exist.
 *
 * @tags Master Data - Customers
 */
class CustomerController extends Controller
{
    private const RELATIONS = ['branch', 'category', 'salesRoute', 'salesRepresentative', 'priceList', 'paymentTerm', 'taxCategory', 'contacts', 'addresses'];

    /**
     * The fields of the mobile customer form. The representative is listed because
     * withOwnRepresentative() already limits its value.
     */
    private const REPRESENTATIVE_FIELDS = ['name', 'business_name', 'branch_id', 'phone', 'email', 'vat_registration_number', 'notes', 'addresses', 'default_sales_representative_id', 'sales_route_id'];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly CustomerVisibility $visibility,
    ) {}

    /**
     * List customers. "search" matches code, name, business name, phone and registration numbers.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'created_at'], [
            'status' => ['nullable', Rule::enum(MasterDataStatus::class)],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'category_id' => ['nullable', 'string', 'size:26'],
            'sales_route_id' => ['nullable', 'string', 'size:26'],
            'sales_representative_id' => ['nullable', 'string', 'size:26'],
            'is_credit_allowed' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = Customer::query()->with(self::RELATIONS)
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['branch_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('branch', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['category_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('category', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['sales_route_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('salesRoute', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['sales_representative_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('salesRepresentative', fn ($r) => $r->where('ulid', $ulid)))
            ->when(isset($validated['is_credit_allowed']), fn ($q) => $q->where('is_credit_allowed', $request->boolean('is_credit_allowed')));
        $this->visibility->apply($query, $this->user($request));

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'business_name', 'phone', 'business_registration_number', 'vat_registration_number']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');

        return CustomerResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $data = $this->withOwnRepresentative($request, $this->onlyRepresentativeFields($request, $request->payload()));

        return ApiResponse::success(new CustomerResource($this->customers->create($data)->load(self::RELATIONS)), 201);
    }

    /**
     * Import customers from spreadsheet rows (one object per row, keyed by column header).
     * Existing codes are updated when the user may update customers. All or nothing: any
     * invalid row answers IMPORT_FAILED with the errors per row and nothing is written.
     * Only users who see every customer may import.
     */
    public function import(Request $request, CustomerImportService $import): JsonResponse
    {
        $validated = $request->validate([
            'rows' => ['required', 'array', 'list', 'min:1', 'max:'.SpreadsheetImporter::MAX_ROWS],
            'rows.*' => ['array'],
        ]);
        if ($this->visibility->restrictedRepresentativeId($this->user($request)) !== null) {
            throw new BusinessRuleException('FORBIDDEN', 'Only users who can see all customers can import customers.', status: 403);
        }

        return ApiResponse::success($import->import($validated['rows'], $this->user($request)->can('master_data.customers.update')));
    }

    public function show(Request $request, Customer $customer): CustomerResource
    {
        $this->ensureVisible($request, $customer);

        return new CustomerResource($customer->load(self::RELATIONS));
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): CustomerResource
    {
        $this->ensureVisible($request, $customer);
        $data = $this->withOwnRepresentative($request, $this->onlyRepresentativeFields($request, $request->payload(), $customer), creating: false);

        return new CustomerResource($this->customers->update($customer, $data)->load(self::RELATIONS));
    }

    /**
     * Replace the customer's credit terms (credit allowed, limit, days, payment term).
     */
    public function updateCredit(UpdateCustomerCreditRequest $request, Customer $customer): CustomerResource
    {
        $this->ensureVisible($request, $customer);

        return new CustomerResource($this->customers->updateCredit($customer, $request->payload())->load(self::RELATIONS));
    }

    /**
     * Set the customer's opening balance. A later call corrects it while editing is allowed
     * ("erp.customer_opening_balance_editable"); otherwise it is accepted once (409 afterwards).
     * Without a date a new balance is dated today and an existing one keeps its date.
     */
    public function storeOpeningBalance(StoreCustomerOpeningBalanceRequest $request, Customer $customer, CustomerOpeningBalanceService $openingBalances): JsonResponse
    {
        $this->ensureVisible($request, $customer);

        return ApiResponse::success($openingBalances->set(
            $customer,
            (string) $request->validated('amount'),
            $request->validated('date'),
        ), 201);
    }

    public function activate(Request $request, Customer $customer): CustomerResource
    {
        $this->ensureVisible($request, $customer);
        $this->ensureMayChangeStatus($request);

        return new CustomerResource($this->customers->setStatus($customer, MasterDataStatus::Active)->load(self::RELATIONS));
    }

    public function deactivate(Request $request, Customer $customer): CustomerResource
    {
        $this->ensureVisible($request, $customer);
        $this->ensureMayChangeStatus($request);

        return new CustomerResource($this->customers->setStatus($customer, MasterDataStatus::Inactive)->load(self::RELATIONS));
    }

    /**
     * Outstanding AR balance and references to the customer's latest invoice and receipt.
     */
    public function transactions(Request $request, Customer $customer): JsonResponse
    {
        $this->ensureVisible($request, $customer);

        return ApiResponse::success($this->customers->transactionSummary($customer));
    }

    /**
     * Every ledger transaction of the customer with a running balance. Without dates the whole
     * history is returned.
     */
    public function statement(Request $request, Customer $customer): JsonResponse
    {
        $this->ensureVisible($request, $customer);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('date_from'), 'after_or_equal:date_from')],
        ]);

        return ApiResponse::success($this->customers->statement($customer, $validated['date_from'] ?? null, $validated['date_to'] ?? null));
    }

    /**
     * What all customers visible to the user owe together, from the customer ledger. Opening
     * balances are included and every posted receipt is deducted.
     */
    public function outstandingSummary(Request $request): JsonResponse
    {
        return ApiResponse::success($this->customers->outstandingSummary(
            $this->visibility->restrictedRepresentativeId($this->user($request)),
        ));
    }

    private function ensureVisible(Request $request, Customer $customer): void
    {
        if (! $this->visibility->canSee($this->user($request), $customer)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    /**
     * A user limited to their own representative may set only REPRESENTATIVE_FIELDS. Another
     * field is accepted when it is empty on create or unchanged on update, so a form that
     * sends every field can still save. Contacts are never rewritten for these users.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function onlyRepresentativeFields(Request $request, array $data, ?Customer $customer = null): array
    {
        if ($this->visibility->restrictedRepresentativeId($this->user($request)) === null) {
            return $data;
        }

        $others = Arr::except($data, [...self::REPRESENTATIVE_FIELDS, 'contacts']);
        $changed = $customer === null
            ? array_keys(array_filter($others, fn (mixed $value): bool => $value !== null))
            : array_keys((clone $customer)->fill($others)->getDirty());
        if (array_key_exists('contacts', $data) && ! $this->sameContacts($data['contacts'], $customer)) {
            $changed[] = 'contacts';
        }

        if ($changed !== []) {
            throw new BusinessRuleException('FORBIDDEN', 'You cannot set these customer fields: '.implode(', ', $changed).'.', status: 403);
        }

        return Arr::except($data, 'contacts');
    }

    /**
     * @param  list<array<string, mixed>>  $contacts
     */
    private function sameContacts(array $contacts, ?Customer $customer): bool
    {
        $stored = $customer?->contacts()->orderBy('id')->get() ?? collect();

        return count($contacts) === $stored->count()
            && collect($contacts)->values()->every(
                fn (array $contact, int $index): bool => collect($contact)->every(fn (mixed $value, string $key): bool => $stored[$index]->getAttribute($key) == $value),
            );
    }

    private function ensureMayChangeStatus(Request $request): void
    {
        if ($this->visibility->restrictedRepresentativeId($this->user($request)) !== null) {
            throw new BusinessRuleException('FORBIDDEN', 'Only users who can see all customers can activate or deactivate customers.', status: 403);
        }
    }

    /**
     * A user limited to their own representative cannot assign a customer to someone else.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withOwnRepresentative(Request $request, array $data, bool $creating = true): array
    {
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($this->user($request));
        if ($ownRepresentativeId === null) {
            return $data;
        }

        $requested = $data['default_sales_representative_id'] ?? null;
        if ($ownRepresentativeId === 0 || ($requested !== null && $requested !== $ownRepresentativeId)
            || (! $creating && array_key_exists('default_sales_representative_id', $data) && $requested === null)) {
            throw new BusinessRuleException('FORBIDDEN', 'You can only maintain customers assigned to your own sales representative.', status: 403);
        }
        if ($creating) {
            $data['default_sales_representative_id'] = $ownRepresentativeId;
        }

        return $data;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
