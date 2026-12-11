<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Http\Requests\StoreJournalEntryRequest;
use App\Modules\Accounting\Http\Resources\JournalEntryResource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * @tags Accounting - Journal Entries
 */
class JournalEntryController extends Controller
{
    public function __construct(private readonly JournalPostingService $posting) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string', 'in:draft,posted,reversed'],
            'journal_source' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $entries = JournalEntry::query()
            ->when($validated['date_from'] ?? null, fn ($q, $date) => $q->where('entry_date', '>=', $date))
            ->when($validated['date_to'] ?? null, fn ($q, $date) => $q->where('entry_date', '<=', $date))
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($validated['journal_source'] ?? null, fn ($q, $source) => $q->where('journal_source', $source))
            ->when($validated['search'] ?? null, fn ($q, $search) => $q->where(
                fn ($inner) => $inner->where('entry_number', 'like', "{$search}%")->orWhere('source_reference', 'like', "{$search}%"),
            ))
            ->orderByDesc('entry_date')->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25);

        return JournalEntryResource::collection($entries);
    }

    /**
     * Create a manual journal entry (draft, or posted immediately when "post" is true).
     */
    public function store(StoreJournalEntryRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $post = (bool) ($validated['post'] ?? false);
        if ($post) {
            Gate::authorize('accounting.journals.post');
        }

        $accountIds = Account::query()->whereIn('code', array_column($validated['lines'], 'account_code'))->pluck('id', 'code');

        $data = new JournalEntryData(
            branchId: (int) $validated['branch_id'],
            entryDate: $validated['entry_date'],
            source: JournalSource::Manual,
            narration: $validated['narration'],
            lines: array_map(fn (array $line): JournalLineData => new JournalLineData(
                (int) $accountIds[$line['account_code']],
                (string) ($line['debit'] ?? '0'),
                (string) ($line['credit'] ?? '0'),
                $line['description'] ?? null,
            ), $validated['lines']),
        );

        $entry = $post ? $this->posting->post($data) : $this->posting->createDraft($data);

        return ApiResponse::success(new JournalEntryResource($entry->load('lines.account')), 201);
    }

    public function show(JournalEntry $journalEntry): JournalEntryResource
    {
        return new JournalEntryResource($journalEntry->load(['lines.account', 'reversalOf', 'reversedBy']));
    }

    public function post(JournalEntry $journalEntry): JournalEntryResource
    {
        return new JournalEntryResource($this->posting->postDraft($journalEntry)->load('lines.account'));
    }

    public function destroy(JournalEntry $journalEntry): JsonResponse
    {
        $this->posting->deleteDraft($journalEntry);

        return ApiResponse::success(['deleted' => true]);
    }

    /**
     * Reverse a posted entry with a mirror entry.
     */
    public function reverse(Request $request, JournalEntry $journalEntry): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'reversal_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $reversal = $this->posting->reverse($journalEntry, $validated['reason'], $validated['reversal_date'] ?? null);

        return ApiResponse::success(new JournalEntryResource($reversal->load(['lines.account', 'reversalOf'])), 201);
    }
}
