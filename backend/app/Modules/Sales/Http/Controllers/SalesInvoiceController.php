<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Sales\Http\Requests\StoreSalesInvoiceRequest;
use App\Modules\Sales\Http\Resources\SalesInvoiceResource;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\FreeIssueService;
use App\Modules\Sales\Services\InvoiceVisibility;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * @tags Sales - Invoices
 */
class SalesInvoiceController extends Controller
{
    public function __construct(
        private readonly SalesInvoiceService $invoices,
        private readonly FreeIssueService $freeIssues,
        private readonly InvoiceVisibility $visibility,
        private readonly CustomerVisibility $customers,
        private readonly InventoryVisibility $stock,
        private readonly SalesReturnService $returns,
    ) {}

    /**
     * List invoices. Filtering by sales representative includes web and mobile invoices alike.
     * Users without "sales.invoices.view_all" only see invoices of their own representative.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        PublicIdInput::toInternalIds($request, ['customer_id' => 'customers', 'sales_representative_id' => 'sales_representatives']);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'customer_id' => ['nullable', 'integer'],
            'sales_representative_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:20'],
            'payment_status' => ['nullable', 'in:unpaid,partial,paid'],
            'origin' => ['nullable', 'in:web,mobile,api,import'],
            'search' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', 'in:invoice_date,-invoice_date,grand_total,-grand_total,invoice_number,-invoice_number'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $sort = $validated['sort'] ?? '-invoice_date';

        $query = SalesInvoice::query()->with(['customer', 'salesRepresentative', 'warehouse']);
        $this->visibility->apply($query, $this->user($request));

        $invoices = $query
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('invoice_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('invoice_date', '<=', $d))
            ->when($validated['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($validated['sales_representative_id'] ?? null, fn ($q, $id) => $q->where('sales_representative_id', $id))
            ->when($validated['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($validated['payment_status'] ?? null, fn ($q, $s) => $q->where('payment_status', $s))
            ->when($validated['origin'] ?? null, fn ($q, $o) => $q->where('origin', $o))
            ->when($validated['search'] ?? null, fn ($q, $s) => $q->where('invoice_number', 'like', "{$s}%"))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25);

        return SalesInvoiceResource::collection($invoices);
    }

    /**
     * The quantities and unit prices these lines would be invoiced at: batch prices, oldest stock
     * first, split where the price changes. "free_issues" lists the goods the lines earn free.
     * Nothing is saved.
     */
    public function previewPrices(Request $request): JsonResponse
    {
        PublicIdInput::toInternalIds($request, [
            'customer_id' => 'customers', 'warehouse_id' => 'warehouses',
            'items.*.product_id' => 'products', 'items.*.unit_id' => 'units_of_measure',
        ]);
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'integer', 'exists:units_of_measure,id'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.is_free_issue' => ['nullable', 'boolean'],
        ]);
        $user = $this->user($request);
        $this->stock->assertMaySellFrom($user, (int) $data['warehouse_id']);
        if (! $this->customers->canSee($user, Customer::query()->findOrFail($data['customer_id']))) {
            throw new BusinessRuleException('CUSTOMER_NOT_FOUND', 'The customer was not found.', status: 404);
        }

        $free = array_map(fn (array $due): array => [
            'product_id' => $due['free_product']->ulid,
            'product_code' => $due['free_product']->code,
            'product_name' => $due['free_product']->name,
            'quantity' => (string) $due['quantity'],
        ], $this->freeIssues->due(array_values($data['items']), $data['invoice_date']));

        return ApiResponse::success(['items' => $this->invoices->previewPrices($data), 'free_issues' => $free]);
    }

    public function store(StoreSalesInvoiceRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $this->preparedData($user, $request->validated()) + ['origin' => 'web'];
        $post = (bool) ($data['post'] ?? false);
        if ($post) {
            Gate::authorize('sales.invoices.post');
        }

        $returned = $data['returns'] ?? [];
        if ($returned !== []) {
            if (! $post) {
                throw new BusinessRuleException('RETURNS_NEED_POSTING', 'Goods returned with a sale can only be recorded when the invoice is posted.');
            }
            Gate::authorize('sales.returns.create');
        }

        $invoice = DB::transaction(function () use ($user, $data, $post, $returned): SalesInvoice {
            $invoice = $this->invoices->createDraft($data);
            if (! $post) {
                return $invoice;
            }

            return $this->invoices->post($invoice, $returned === [] ? null : function (SalesInvoice $posted) use ($user, $returned): void {
                $this->returns->createWithoutInvoice($user, [
                    'customer' => $posted->customer->ulid,
                    'warehouse_id' => $posted->warehouse->ulid,
                    'return_date' => $posted->invoice_date->toDateString(),
                    'origin' => 'web',
                    'items' => $returned,
                ], $posted);
            });
        });

        return ApiResponse::success(new SalesInvoiceResource($invoice->load(['branch', 'customer', 'salesRepresentative', 'items.product', 'items.taxes', 'warehouse'])), 201);
    }

    /**
     * Edit a draft or posted invoice. A posted invoice is reversed and reissued under a new
     * number (a "reason" is then required), so the response may be a different invoice.
     */
    public function update(StoreSalesInvoiceRequest $request, SalesInvoice $salesInvoice): SalesInvoiceResource
    {
        $this->ensureVisible($request, $salesInvoice);
        $user = $this->user($request);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:400']])['reason'] ?? null;
        $data = $this->preparedData($user, $request->validated());
        $post = (bool) ($data['post'] ?? false);
        if ($post) {
            Gate::authorize('sales.invoices.post');
        }
        if (($data['returns'] ?? []) !== []) {
            throw new BusinessRuleException('RETURNS_NOT_EDITABLE', 'Record returned goods from the invoice, not while editing it.');
        }

        $invoice = $this->invoices->edit($salesInvoice, $data, $post, $reason);

        return new SalesInvoiceResource($invoice->load(['branch', 'customer', 'salesRepresentative', 'items.product', 'items.unit', 'items.taxes', 'warehouse']));
    }

    public function show(Request $request, SalesInvoice $salesInvoice): SalesInvoiceResource
    {
        $this->ensureVisible($request, $salesInvoice);

        return new SalesInvoiceResource($salesInvoice->load([
            'branch', 'customer', 'salesRepresentative', 'items.product', 'items.unit', 'items.taxes', 'warehouse',
            'receiptAllocations.receipt.payments.paymentMethod', 'receiptAllocations.receipt.payments.cheque',
            'salesReturns.items.product',
        ]));
    }

    public function post(Request $request, SalesInvoice $salesInvoice): SalesInvoiceResource
    {
        $this->ensureVisible($request, $salesInvoice);

        return new SalesInvoiceResource($this->invoices->post($salesInvoice)->load(['branch', 'customer', 'salesRepresentative', 'items.product', 'warehouse']));
    }

    public function cancel(Request $request, SalesInvoice $salesInvoice): SalesInvoiceResource
    {
        $this->ensureVisible($request, $salesInvoice);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return new SalesInvoiceResource($this->invoices->cancelDraft($salesInvoice, $validated['reason']));
    }

    public function reverse(Request $request, SalesInvoice $salesInvoice): SalesInvoiceResource
    {
        $this->ensureVisible($request, $salesInvoice);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return new SalesInvoiceResource($this->invoices->reverse($salesInvoice, $validated['reason']));
    }

    /**
     * Out-of-scope invoices answer 404 so another representative's invoice ids cannot be probed.
     */
    private function ensureVisible(Request $request, SalesInvoice $invoice): void
    {
        if (! $this->visibility->canSee($this->user($request), $invoice)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    /**
     * A user linked to a sales representative, without "sales.invoices.view_all", creates
     * invoices only under their own representative and only for customers assigned to them.
     * Users with no linked representative (office staff) are not restricted here.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withOwnRepresentativeScope(User $user, array $data): array
    {
        $ownRepresentativeId = $this->visibility->restrictedRepresentativeId($user);
        if ($ownRepresentativeId === null || $ownRepresentativeId === 0) {
            return $data;
        }

        if (isset($data['sales_representative_id']) && (int) $data['sales_representative_id'] !== $ownRepresentativeId) {
            throw new BusinessRuleException('FORBIDDEN', 'You can only create invoices for your own sales representative.', status: 403);
        }
        $customer = Customer::query()->findOrFail($data['customer_id']);
        if (! $this->customers->canSee($user, $customer)) {
            throw new BusinessRuleException('CUSTOMER_NOT_ASSIGNED', "Customer {$customer->code} is not assigned to your sales representative.", status: 403);
        }

        return ['sales_representative_id' => $ownRepresentativeId] + $data;
    }

    /**
     * The checks every invoice written from the web passes, for both creating and editing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function preparedData(User $user, array $data): array
    {
        $data = $this->withOwnRepresentativeScope($user, $data);
        $this->stock->assertMaySellFrom($user, (int) $data['warehouse_id']);
        $data['allow_price_override'] = $user->hasPermission('sales.prices.override');
        // Scheme free lines are worked out by the server; only manual ones need the permission.
        $data['apply_free_issues'] = true;
        $hasFreeIssue = array_filter($data['items'], fn (array $item): bool => (bool) ($item['is_free_issue'] ?? false) && empty($item['free_issue_scheme_id'])) !== [];
        if ($hasFreeIssue && ! $user->hasPermission('sales.free_issue.create')) {
            throw new BusinessRuleException('FREE_ISSUE_NOT_ALLOWED', 'You are not allowed to issue goods free of charge.', status: 403);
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
