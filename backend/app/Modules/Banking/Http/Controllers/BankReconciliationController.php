<?php

namespace App\Modules\Banking\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankTransaction;
use App\Modules\Banking\Services\BankReconciliationService;
use App\Modules\Banking\Services\BankTransactionService;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\PublicReference;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @tags Banking - Bank Reconciliation
 */
class BankReconciliationController extends Controller
{
    public function __construct(
        private readonly BankReconciliationService $reconciliations,
        private readonly BankTransactionService $transactions,
    ) {}

    /** List reconciliations, newest statement first. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['statement_date', 'created_at'], [
            'bank_account_id' => ['nullable', 'string', 'size:26'],
            'status' => ['nullable', Rule::in([BankReconciliation::DRAFT, BankReconciliation::COMPLETED])],
        ]));

        $query = BankReconciliation::query()->with('account')->withCount('lines')
            ->when($validated['bank_account_id'] ?? null, fn ($q, string $v) => $q->whereIn('cash_bank_account_id', CashBankAccount::query()->where('ulid', $v)->select('id')))
            ->when($validated['status'] ?? null, fn ($q, string $v) => $q->where('status', $v));
        ListQuery::sort($query, $validated['sort'] ?? null, '-statement_date');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (BankReconciliation $r): array => $this->present($r)),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /** Bank accounts with their last reconciled statement, and the accounts a bank charge or interest can post to. */
    public function options(): JsonResponse
    {
        $banks = CashBankAccount::query()->where('is_active', true)->where('account_kind', 'bank')->orderBy('code')->get();
        $last = BankReconciliation::query()->where('status', BankReconciliation::COMPLETED)->orderBy('statement_date')->get()->keyBy('cash_bank_account_id');
        $draft = BankReconciliation::query()->where('status', BankReconciliation::DRAFT)->get()->keyBy('cash_bank_account_id');

        return ApiResponse::success([
            'bank_accounts' => $banks->map(fn (CashBankAccount $a): array => [
                'id' => $a->ulid, 'code' => $a->code, 'name' => $a->name,
                'last_statement_date' => $last->get($a->id)?->statement_date->toDateString(),
                'last_statement_balance' => $last->get($a->id)?->statement_closing_balance,
                'draft_id' => $draft->get($a->id)?->ulid,
            ])->values(),
            'counter_accounts' => Account::query()->where('is_active', true)->where('allow_manual_entries', true)->where('is_control_account', false)
                ->whereNotIn('id', CashBankAccount::query()->select('gl_account_id'))->orderBy('code')->get()
                ->map(fn (Account $a): array => ['id' => $a->ulid, 'code' => $a->code, 'name' => $a->name])->values(),
        ]);
    }

    /** Start a reconciliation. "statement_opening_balance" is needed only for an account's first one. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'statement_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'statement_closing_balance' => ['required', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'statement_opening_balance' => ['nullable', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $reconciliation = $this->reconciliations->start(
            (int) CashBankAccount::query()->where('ulid', $validated['bank_account_id'])->value('id'),
            $validated['statement_date'],
            (string) $validated['statement_closing_balance'],
            isset($validated['statement_opening_balance']) ? (string) $validated['statement_opening_balance'] : null,
            $validated['notes'] ?? null,
        );

        return ApiResponse::success($this->detail($reconciliation), 201);
    }

    public function show(BankReconciliation $reconciliation): JsonResponse
    {
        return ApiResponse::success($this->detail($reconciliation));
    }

    /** Change the statement closing balance (and the opening balance of an account's first reconciliation). */
    public function update(Request $request, BankReconciliation $reconciliation): JsonResponse
    {
        $validated = $request->validate([
            'statement_closing_balance' => ['required', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'statement_opening_balance' => ['nullable', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $this->reconciliations->updateStatement(
            $reconciliation,
            (string) $validated['statement_closing_balance'],
            isset($validated['statement_opening_balance']) ? (string) $validated['statement_opening_balance'] : null,
            $validated['notes'] ?? null,
        );

        return ApiResponse::success($this->detail($reconciliation->refresh()));
    }

    /** Replace the ticked ledger lines. Send the complete list of line ids that appear on the statement. */
    public function tick(Request $request, BankReconciliation $reconciliation): JsonResponse
    {
        $validated = $request->validate(['line_ids' => ['present', 'array', 'max:5000'], 'line_ids.*' => ['integer', 'distinct']]);
        $this->reconciliations->tick($reconciliation, array_map('intval', $validated['line_ids']));

        return ApiResponse::success($this->detail($reconciliation->refresh()));
    }

    public function complete(BankReconciliation $reconciliation): JsonResponse
    {
        return ApiResponse::success($this->detail($this->reconciliations->complete($reconciliation)));
    }

    public function reopen(Request $request, BankReconciliation $reconciliation): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return ApiResponse::success($this->detail($this->reconciliations->reopen($reconciliation, $validated['reason'])));
    }

    public function destroy(BankReconciliation $reconciliation): JsonResponse
    {
        $this->reconciliations->discard($reconciliation);

        return ApiResponse::success(null);
    }

    /** Record a bank charge or interest the statement shows and the books do not. */
    public function storeTransaction(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bank_account_id' => ['required', 'string', 'size:26', 'exists:cash_bank_accounts,ulid'],
            'transaction_type' => ['required', Rule::in([BankTransaction::CHARGE, BankTransaction::INTEREST])],
            'transaction_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'counter_account_id' => ['required', 'string', 'size:26', 'exists:accounts,ulid'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $transaction = $this->transactions->record(
            (int) CashBankAccount::query()->where('ulid', $validated['bank_account_id'])->value('id'),
            $validated['transaction_type'],
            $validated['transaction_date'],
            (string) $validated['amount'],
            (int) Account::query()->where('ulid', $validated['counter_account_id'])->value('id'),
            $validated['reference'] ?? null,
            $validated['description'] ?? null,
        );

        return ApiResponse::success([
            'id' => $transaction->ulid,
            'transaction_number' => $transaction->transaction_number,
            'transaction_type' => $transaction->transaction_type,
            'transaction_date' => $transaction->transaction_date->toDateString(),
            'amount' => (string) $transaction->amount,
        ], 201);
    }

    /** Import the bank statement lines (replaces earlier imports) and match them to the ledger. */
    public function importStatement(Request $request, BankReconciliation $reconciliation): JsonResponse
    {
        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:5000'],
            'lines.*.date' => ['required', 'date_format:Y-m-d'],
            'lines.*.amount' => ['required', 'numeric', 'not_in:0', 'between:-999999999999.99,999999999999.99'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.reference' => ['nullable', 'string', 'max:100'],
        ]);
        $result = $this->reconciliations->importStatement($reconciliation, array_map(fn (array $l): array => [
            'date' => $l['date'], 'amount' => (string) $l['amount'], 'description' => $l['description'] ?? null, 'reference' => $l['reference'] ?? null,
        ], $validated['lines']));

        return ApiResponse::success($this->detail($reconciliation->refresh()) + ['import' => $result]);
    }

    /** Match the statement lines that are still open. */
    public function autoMatch(BankReconciliation $reconciliation): JsonResponse
    {
        $matched = $this->reconciliations->autoMatch($reconciliation);

        return ApiResponse::success($this->detail($reconciliation->refresh()) + ['import' => ['imported' => 0, 'matched' => $matched]]);
    }

    /** Match a statement line to a ledger line, or send null to remove the match. */
    public function matchLine(Request $request, BankReconciliation $reconciliation, int $statementLine): JsonResponse
    {
        $validated = $request->validate(['journal_entry_line_id' => ['present', 'nullable', 'integer']]);
        $this->reconciliations->matchLine($reconciliation, $statementLine, $validated['journal_entry_line_id'] === null ? null : (int) $validated['journal_entry_line_id']);

        return ApiResponse::success($this->detail($reconciliation->refresh()));
    }

    /** Bank charges and interest recorded, newest first. */
    public function transactions(Request $request): JsonResponse
    {
        $validated = $request->validate(ListQuery::rules(['transaction_date', 'created_at'], [
            'bank_account_id' => ['nullable', 'string', 'size:26'],
        ]));
        $query = BankTransaction::query()->with('account')
            ->when($validated['bank_account_id'] ?? null, fn ($q, string $v) => $q->whereIn('cash_bank_account_id', CashBankAccount::query()->where('ulid', $v)->select('id')));
        ListQuery::sort($query, $validated['sort'] ?? null, '-transaction_date');
        $page = $query->paginate(ListQuery::perPage($validated));

        return ApiResponse::success(
            collect($page->items())->map(fn (BankTransaction $t): array => [
                'id' => $t->ulid, 'transaction_number' => $t->transaction_number, 'transaction_type' => $t->transaction_type,
                'transaction_date' => $t->transaction_date->toDateString(), 'amount' => (string) $t->amount, 'status' => $t->status,
                'reference' => $t->reference, 'description' => $t->description, 'bank_account' => $t->account ? PublicReference::of($t->account) : null,
            ]),
            meta: ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /** Reverse a bank charge or interest. */
    public function reverseTransaction(Request $request, BankTransaction $bankTransaction): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->transactions->reverse($bankTransaction, $validated['reason']);

        return ApiResponse::success(['id' => $bankTransaction->ulid, 'status' => 'reversed']);
    }

    /** @return array<string, mixed> */
    private function present(BankReconciliation $r): array
    {
        return [
            'id' => $r->ulid,
            'bank_account' => $r->account ? PublicReference::of($r->account) : null,
            'statement_date' => $r->statement_date->toDateString(),
            'statement_opening_balance' => (string) $r->statement_opening_balance,
            'statement_closing_balance' => (string) $r->statement_closing_balance,
            'book_balance' => (string) $r->book_balance,
            'difference' => (string) $r->difference,
            'status' => $r->status,
            'notes' => $r->notes,
            'ticked_count' => (int) ($r->lines_count ?? 0),
            'completed_at' => $r->completed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(BankReconciliation $r): array
    {
        $r->refresh()->load('account')->loadCount('lines');
        $ticked = DB::table('bank_reconciliation_lines')->where('bank_reconciliation_id', $r->id)->pluck('journal_entry_line_id')->flip();
        $lines = $r->status === BankReconciliation::DRAFT
            ? $this->reconciliations->candidates($r)
            : $this->reconciliations->candidates($r)->filter(fn ($row): bool => $ticked->has($row->id))->values();

        $partners = $this->reconciliations->partnerMap($lines->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $statement = DB::table('bank_statement_lines')->where('bank_reconciliation_id', $r->id)->orderBy('line_date')->orderBy('id')->get();
        $matchedTo = $statement->whereNotNull('journal_entry_line_id')->pluck('id', 'journal_entry_line_id');

        return $this->present($r) + [
            'statement_lines' => $statement->map(fn ($s): array => [
                'id' => (int) $s->id, 'date' => $s->line_date, 'description' => $s->description, 'reference' => $s->reference,
                'amount' => (string) $s->amount, 'matched_line_id' => $s->journal_entry_line_id === null ? null : (int) $s->journal_entry_line_id, 'match_method' => $s->match_method,
            ])->values(),
            'unmatched_statement_count' => $statement->whereNull('journal_entry_line_id')->count(),
            'lines' => $lines->map(fn ($row): array => [
                'id' => (int) $row->id,
                'entry_date' => $row->entry_date,
                'entry_number' => $row->entry_number,
                'source' => $row->journal_source,
                'reference' => $row->source_reference,
                'description' => $row->description ?? $row->narration,
                'debit' => (string) $row->debit,
                'credit' => (string) $row->credit,
                'ticked' => $ticked->has($row->id),
                'pair_line_id' => isset($partners[(int) $row->id]) ? $partners[(int) $row->id] : null,
                'statement_line_id' => $matchedTo->has((int) $row->id) ? (int) $matchedTo[(int) $row->id] : null,
            ])->values(),
        ];
    }
}
