<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\GoodsReceivedNoteItem;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchaseInvoiceItem;
use App\Modules\Purchasing\Services\PurchaseInvoiceService;
use App\Modules\Suppliers\Models\Supplier;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @tags Purchasing - Supplier Invoices
 */
class PurchaseInvoiceController extends Controller
{
    private const RELATIONS = ['supplier', 'items.product', 'items.unit', 'items.goodsReceivedNoteItem'];

    public function __construct(private readonly PurchaseInvoiceService $invoices) {}

    /**
     * List supplier invoices. "search" matches our number and the supplier's invoice number.
     * "open_only" keeps posted invoices that still have a balance.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['invoice_date', 'due_date', 'invoice_number', 'grand_total', 'balance_due'], [
            'status' => ['nullable', Rule::in(['draft', 'posted', 'cancelled', 'reversed'])],
            'payment_status' => ['nullable', Rule::in(['unpaid', 'partial', 'paid'])],
            'supplier_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'open_only' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = PurchaseInvoice::query()->with('supplier')
            ->when($validated['status'] ?? null, fn ($q, string $v) => $q->where('status', $v))
            ->when($validated['payment_status'] ?? null, fn ($q, string $v) => $q->where('payment_status', $v))
            ->when($validated['supplier_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('supplier', fn ($r) => $r->where('ulid', $ulid)))
            ->when($validated['date_from'] ?? null, fn ($q, string $d) => $q->where('invoice_date', '>=', $d))
            ->when($validated['date_to'] ?? null, fn ($q, string $d) => $q->where('invoice_date', '<=', $d))
            ->when($request->boolean('open_only'), fn ($q) => $q->where('status', 'posted')->where('balance_due', '>', 0));

        ListQuery::search($query, $validated['search'] ?? null, ['invoice_number', 'supplier_invoice_number']);
        ListQuery::sort($query, $validated['sort'] ?? null, '-invoice_date');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (PurchaseInvoice $i): array => $this->present($i, false)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /**
     * Posted GRN lines of a supplier that still wait for an invoice: the picker for a new invoice.
     */
    public function uninvoiced(Supplier $supplier): JsonResponse
    {
        $notes = GoodsReceivedNote::query()->where('supplier_id', $supplier->id)->where('status', StockDocumentStatus::Posted)->orderBy('received_date')->orderBy('id')->get()->keyBy('id');
        $items = GoodsReceivedNoteItem::query()->with(['product', 'unit'])->whereIn('goods_received_note_id', $notes->keys())->orderBy('goods_received_note_id')->orderBy('line_number')->get();

        $rows = [];
        foreach ($items as $item) {
            $remainingBase = $this->invoices->remaining($item);
            if (! $remainingBase->isPositive()) {
                continue;
            }
            $grn = $notes->get($item->goods_received_note_id);
            $rows[] = [
                'grn_id' => $grn->ulid,
                'grn_number' => $grn->grn_number,
                'received_date' => $grn->received_date->toDateString(),
                'line_number' => $item->line_number,
                'product' => PublicReference::of($item->product),
                'unit' => PublicReference::of($item->unit),
                'quantity' => (string) $item->quantity,
                'remaining_quantity' => (string) Decimal::quantity($remainingBase->dividedBy($item->conversion_factor, 8, RoundingMode::HalfUp)),
                'unit_cost' => (string) $item->unit_cost,
            ];
        }

        return ApiResponse::success($rows);
    }

    /**
     * Create a draft invoice from GRN lines. Quantities are in the GRN line's own unit and
     * are priced at the GRN cost.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'string', 'size:26', Rule::exists('suppliers', 'ulid')->whereNull('deleted_at')],
            'supplier_invoice_number' => ['required', 'string', 'max:60'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.grn_id' => ['required', 'string', 'size:26', 'exists:goods_received_notes,ulid'],
            'items.*.line_number' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
        ]);

        $grnIds = GoodsReceivedNote::query()->whereIn('ulid', array_column($validated['items'], 'grn_id'))->pluck('id', 'ulid');
        $lineIds = [];
        $items = [];
        foreach ($validated['items'] as $row) {
            $itemId = GoodsReceivedNoteItem::query()->where('goods_received_note_id', $grnIds[$row['grn_id']])->where('line_number', $row['line_number'])->value('id')
                ?? throw new BusinessRuleException('GRN_LINE_NOT_FOUND', "GRN line {$row['line_number']} was not found.");
            if (isset($lineIds[$itemId])) {
                throw new BusinessRuleException('GRN_LINE_DUPLICATED', 'A GRN line can appear only once on an invoice.');
            }
            $lineIds[$itemId] = true;
            $items[] = ['goods_received_note_item_id' => (int) $itemId, 'quantity' => (string) $row['quantity']];
        }

        $invoice = $this->invoices->createDraft([
            'supplier_id' => (int) Supplier::query()->where('ulid', $validated['supplier_id'])->value('id'),
            'supplier_invoice_number' => trim($validated['supplier_invoice_number']),
            'invoice_date' => $validated['invoice_date'],
            'due_date' => $validated['due_date'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'items' => $items,
        ]);

        return ApiResponse::success($this->present($invoice->load(self::RELATIONS)), 201);
    }

    public function show(PurchaseInvoice $purchaseInvoice): JsonResponse
    {
        return ApiResponse::success($this->present($purchaseInvoice->load(self::RELATIONS)));
    }

    public function post(PurchaseInvoice $purchaseInvoice): JsonResponse
    {
        return ApiResponse::success($this->present($this->invoices->post($purchaseInvoice)->load(self::RELATIONS)));
    }

    public function cancel(Request $request, PurchaseInvoice $purchaseInvoice): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->invoices->cancelDraft($purchaseInvoice, $validated['reason'])->load(self::RELATIONS)));
    }

    public function reverse(Request $request, PurchaseInvoice $purchaseInvoice): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->present($this->invoices->reverse($purchaseInvoice, $validated['reason'])->load(self::RELATIONS)));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PurchaseInvoice $invoice, bool $withItems = true): array
    {
        $row = [
            'id' => $invoice->ulid,
            'invoice_number' => $invoice->invoice_number,
            'supplier_invoice_number' => $invoice->supplier_invoice_number,
            'supplier' => PublicReference::of($invoice->supplier),
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'status' => $invoice->status->value,
            'payment_status' => $invoice->payment_status->value,
            'grand_total' => (string) $invoice->grand_total,
            'amount_paid' => (string) $invoice->amount_paid,
            'amount_credited' => (string) $invoice->amount_credited,
            'balance_due' => (string) $invoice->balance_due,
            'notes' => $invoice->notes,
            'posted_at' => $invoice->posted_at?->toIso8601ZuluString(),
            'reversal_reason' => $invoice->reversal_reason,
        ];

        if ($withItems) {
            $grnNumbers = GoodsReceivedNote::query()->whereIn('id', $invoice->items->map(fn (PurchaseInvoiceItem $i) => $i->goodsReceivedNoteItem?->goods_received_note_id)->filter())->pluck('grn_number', 'id');
            $row['items'] = $invoice->items->map(fn (PurchaseInvoiceItem $item): array => [
                'line_number' => $item->line_number,
                'grn_number' => $grnNumbers[$item->goodsReceivedNoteItem?->goods_received_note_id] ?? null,
                'grn_line_number' => $item->goodsReceivedNoteItem?->line_number,
                'product' => PublicReference::of($item->product),
                'unit' => PublicReference::of($item->unit),
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'line_total' => (string) $item->line_total,
            ])->values();
        }

        return $row;
    }
}
