<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\Decimal;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierLedgerEntry;
use App\Modules\Purchasing\Services\SupplierLedgerService;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Purchasing - Supplier Payables
 */
class SupplierStatementController extends Controller
{
    public function __construct(private readonly SupplierLedgerService $ledger) {}

    /**
     * Suppliers with their payable balance (owed to them) and open invoice count. Suppliers
     * with a zero balance and no open invoices are left out unless "include_zero" is set.
     */
    public function payables(Request $request): JsonResponse
    {
        $validated = $request->validate(['include_zero' => ['nullable', 'in:0,1,true,false']]);

        $balances = SupplierLedgerEntry::query()->selectRaw('supplier_id, SUM(credit - debit) AS balance')->groupBy('supplier_id')->pluck('balance', 'supplier_id');
        $open = PurchaseInvoice::query()->where('status', 'posted')->where('balance_due', '>', 0)
            ->selectRaw('supplier_id, COUNT(*) AS open_count, SUM(balance_due) AS open_total, SUM(CASE WHEN due_date < CURDATE() THEN balance_due ELSE 0 END) AS overdue_total')
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');

        $suppliers = Supplier::query()->whereIn('id', $balances->keys()->merge($open->keys())->unique())->orderBy('name')->get();

        $rows = $suppliers->map(fn (Supplier $s): array => [
            'supplier' => PublicReference::of($s),
            'balance' => (string) Decimal::money($balances[$s->id] ?? 0),
            'open_invoices' => (int) ($open[$s->id]->open_count ?? 0),
            'open_total' => (string) Decimal::money($open[$s->id]->open_total ?? 0),
            'overdue_total' => (string) Decimal::money($open[$s->id]->overdue_total ?? 0),
        ])->filter(fn (array $r): bool => $request->boolean('include_zero') || $r['balance'] !== '0.00' || $r['open_invoices'] > 0)->values();

        return ApiResponse::success($rows, meta: ['total_balance' => (string) Decimal::money(Decimal::sum($rows->pluck('balance')))]);
    }

    /**
     * Supplier account statement for a period: opening balance, every ledger entry with a
     * running balance, closing balance. Positive balances are amounts we owe.
     */
    public function statement(Request $request, Supplier $supplier): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $opening = Decimal::of($this->ledger->balance($supplier->id, date('Y-m-d', strtotime($validated['date_from'].' -1 day'))));
        $running = $opening;
        $debits = $credits = Decimal::of(0);

        $entries = SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)
            ->whereBetween('entry_date', [$validated['date_from'], $validated['date_to']])
            ->orderBy('entry_date')->orderBy('id')->get()
            ->map(function (SupplierLedgerEntry $e) use (&$running, &$debits, &$credits): array {
                $running = $running->plus($e->credit)->minus($e->debit);
                $debits = $debits->plus($e->debit);
                $credits = $credits->plus($e->credit);

                return [
                    'date' => $e->entry_date->toDateString(),
                    'document_type' => $e->document_type,
                    'document_number' => $e->document_number,
                    'description' => $e->description,
                    'debit' => (string) $e->debit,
                    'credit' => (string) $e->credit,
                    'balance' => (string) Decimal::money($running),
                ];
            })->values();

        return ApiResponse::success([
            'supplier' => PublicReference::of($supplier),
            'date_from' => $validated['date_from'],
            'date_to' => $validated['date_to'],
            'opening_balance' => (string) Decimal::money($opening),
            'total_debits' => (string) Decimal::money($debits),
            'total_credits' => (string) Decimal::money($credits),
            'closing_balance' => (string) Decimal::money($running),
            'entries' => $entries,
        ]);
    }
}
