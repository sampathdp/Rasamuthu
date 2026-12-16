<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicIdInput;
use App\Modules\Identity\Models\User;
use App\Modules\Sales\Http\Requests\StoreSalesReturnRequest;
use App\Modules\Sales\Http\Resources\SalesReturnResource;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\InvoiceVisibility;
use App\Modules\Sales\Services\SalesReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Sales - Returns
 */
class SalesReturnController extends Controller
{
    public function __construct(
        private readonly SalesReturnService $returns,
        private readonly InvoiceVisibility $visibility,
    ) {}

    /**
     * List returns. Users without "sales.invoices.view_all" only see returns of their own representative.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        PublicIdInput::toInternalIds($request, ['customer_id' => 'customers', 'sales_invoice_id' => 'sales_invoices']);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'customer_id' => ['nullable', 'integer'],
            'sales_invoice_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = SalesReturn::query()->with(['customer', 'salesRepresentative', 'salesInvoice']);
        $this->visibility->apply($query, $this->user($request));

        $returns = $query
            ->when($validated['date_from'] ?? null, fn ($q, $d) => $q->where('return_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, $d) => $q->where('return_date', '<=', $d))
            ->when($validated['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($validated['sales_invoice_id'] ?? null, fn ($q, $id) => $q->where('sales_invoice_id', $id))
            ->when($validated['search'] ?? null, fn ($q, $s) => $q->where('return_number', 'like', "{$s}%"))
            ->orderByDesc('return_date')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25);

        return SalesReturnResource::collection($returns);
    }

    public function store(StoreSalesReturnRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validated();

        if (empty($validated['sales_invoice_id'])) {
            $return = $this->returns->createWithoutInvoice($user, [
                'customer' => $validated['customer_id'],
                'origin' => 'web',
            ] + $validated);

            return ApiResponse::success(new SalesReturnResource($return->load(['customer', 'salesRepresentative', 'salesInvoice', 'items.product'])), 201);
        }

        $invoice = SalesInvoice::query()->where('ulid', $validated['sales_invoice_id'])->firstOrFail();
        if (! $this->visibility->canSee($user, $invoice)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        $return = $this->returns->createAndPost([
            'invoice_id' => (int) $invoice->id,
            'return_date' => $validated['return_date'],
            'reason' => $validated['reason'] ?? null,
            'origin' => 'web',
            'items' => $validated['items'],
        ]);

        return ApiResponse::success(new SalesReturnResource($return->load(['customer', 'salesRepresentative', 'salesInvoice', 'items.product'])), 201);
    }

    public function show(Request $request, SalesReturn $salesReturn): SalesReturnResource
    {
        $salesReturn->loadMissing('salesInvoice');
        $probe = new SalesInvoice(['sales_representative_id' => $salesReturn->sales_representative_id]);
        if (! $this->visibility->canSee($this->user($request), $probe)) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }

        return new SalesReturnResource($salesReturn->load(['customer', 'salesRepresentative', 'salesInvoice', 'items.product']));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
