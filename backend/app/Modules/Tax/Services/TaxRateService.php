<?php

namespace App\Modules\Tax\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\User;
use App\Modules\Tax\Models\TaxRate;
use App\Modules\Tax\Models\TaxType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for tax rates, with maker-checker approval.
 *
 * - New rates are PENDING. TaxCalculator ignores pending rates. Only pending rates can be
 *   edited or deleted ("tax.manage").
 * - Approval ("tax.rates.approve") must be done by someone other than the person who entered
 *   the rate (erp.tax.require_independent_approval).
 * - Windows of rates for the same tax type and category never overlap. A new rate may overlap
 *   one approved earlier rate when entered with "supersede": that rate is end-dated when the new
 *   rate is APPROVED, so no date is ever left without its approved rate in between.
 * - A rate whose window covers dates that already have non-cancelled documents of the tax
 *   category is refused (at entry and at approval): a backdated rate would make those documents
 *   irreproducible from the configuration.
 * - An approved rate keeps its rate and start date forever. Its end date may be set (by an
 *   approver) only on or after the last document that used it.
 * - Writes lock the tax type row, so concurrent rate entry for one type is serialised.
 */
class TaxRateService
{
    private const OPEN_END = '9999-12-31';

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly TaxUsageInspector $usage,
        private readonly TaxCalculator $calculator,
    ) {}

    /**
     * @param  array{tax_type_id: int, tax_category_id: int, rate: string, effective_from: string, effective_to?: string|null, legal_reference?: string|null, notes?: string|null, supersede?: bool}  $data
     */
    public function create(array $data): TaxRate
    {
        return DB::transaction(function () use ($data): TaxRate {
            TaxType::query()->lockForUpdate()->findOrFail($data['tax_type_id']);
            $supersede = (bool) ($data['supersede'] ?? false);
            unset($data['supersede']);

            $rate = new TaxRate($data);
            $this->assertDates($rate);
            $this->assertNoOverlap($rate, $supersede);
            $this->assertNoDocumentsInWindow($rate);

            $rate->save();
            $this->auditLogger->record('tax_rate_created', 'tax', $rate, newValues: $this->snapshot($rate) + ['supersede' => $supersede]);

            return $rate;
        });
    }

    /**
     * @param  array<string, mixed>  $data  rate, effective_from, effective_to, legal_reference, notes, supersede
     */
    public function update(TaxRate $rate, array $data, User $user): TaxRate
    {
        return DB::transaction(function () use ($rate, $data, $user): TaxRate {
            TaxType::query()->lockForUpdate()->findOrFail($rate->tax_type_id);
            /** @var TaxRate $rate */
            $rate = TaxRate::query()->lockForUpdate()->findOrFail($rate->id);
            $supersede = (bool) ($data['supersede'] ?? false);
            $originalEnd = $rate->effective_to?->toDateString();
            $rate->fill(array_intersect_key($data, array_flip(['rate', 'effective_from', 'effective_to', 'legal_reference', 'notes'])));
            if (! $rate->isDirty()) {
                return $rate;
            }
            $this->assertDates($rate);

            if ($rate->isApproved()) {
                $this->assertApprovedRateChange($rate, $user, $originalEnd);
            } else {
                $this->assertNoOverlap($rate, $supersede);
                $this->assertNoDocumentsInWindow($rate);
            }

            $this->auditLogger->recordModelChanges('tax_rate_updated', 'tax', $rate);
            $rate->save();
            $this->calculator->flushCache();

            return $rate;
        });
    }

    public function delete(TaxRate $rate): void
    {
        DB::transaction(function () use ($rate): void {
            /** @var TaxRate $rate */
            $rate = TaxRate::query()->lockForUpdate()->findOrFail($rate->id);
            if ($rate->isApproved()) {
                throw new BusinessRuleException('TAX_RATE_APPROVED', 'Approved tax rates cannot be deleted. Set an end date instead.', status: 409);
            }

            $this->auditLogger->record('tax_rate_deleted', 'tax', $rate, $this->snapshot($rate));
            $rate->delete();
        });
    }

    public function approve(TaxRate $rate, User $approver): TaxRate
    {
        return DB::transaction(function () use ($rate, $approver): TaxRate {
            /** @var TaxType $type */
            $type = TaxType::query()->lockForUpdate()->findOrFail($rate->tax_type_id);
            /** @var TaxRate $rate */
            $rate = TaxRate::query()->lockForUpdate()->findOrFail($rate->id);
            if ($rate->isApproved()) {
                throw new BusinessRuleException('TAX_RATE_ALREADY_APPROVED', 'This tax rate is already approved.', status: 409);
            }
            if (config('erp.tax.require_independent_approval', true) && $rate->created_by !== null && (int) $rate->created_by === (int) $approver->id) {
                throw new BusinessRuleException('TAX_RATE_SELF_APPROVAL', 'A tax rate must be approved by someone other than the person who entered it.', status: 403);
            }
            $this->assertTypeAccounts($type);
            $this->assertNoDocumentsInWindow($rate);

            $overlapping = $this->overlapping($rate);
            $pending = array_values(array_filter($overlapping, fn (TaxRate $other): bool => ! $other->isApproved()));
            $approved = array_values(array_filter($overlapping, fn (TaxRate $other): bool => $other->isApproved()));
            if ($pending !== []) {
                $this->throwOverlap($pending);
            }
            if ($approved !== []) {
                $this->closePredecessor($rate, $approved);
            }

            $rate->forceFill(['approved_by' => $approver->id, 'approved_at' => now()])->save();
            $this->auditLogger->record('tax_rate_approved', 'tax', $rate, newValues: $this->snapshot($rate) + ['approved_by' => $approver->id]);
            $this->calculator->flushCache();

            return $rate;
        });
    }

    /**
     * Rates of the same type and category whose windows overlap $rate's window.
     *
     * @return list<TaxRate>
     */
    public function overlapping(TaxRate $rate): array
    {
        $from = $this->dateString($rate->effective_from);
        $to = $rate->effective_to !== null ? $this->dateString($rate->effective_to) : self::OPEN_END;

        return array_values(TaxRate::query()
            ->where('tax_type_id', $rate->tax_type_id)
            ->where('tax_category_id', $rate->tax_category_id)
            ->when($rate->exists, fn ($query) => $query->whereKeyNot($rate->id))
            ->where('effective_from', '<=', $to)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->orderBy('effective_from')
            ->get()
            ->all());
    }

    /**
     * Pending rates never overlap anything. An approved overlap is allowed only with "supersede"
     * and only in the shape closePredecessor() can resolve.
     */
    private function assertNoOverlap(TaxRate $rate, bool $supersede): void
    {
        $overlapping = $this->overlapping($rate);
        if ($overlapping === []) {
            return;
        }
        $approved = array_values(array_filter($overlapping, fn (TaxRate $other): bool => $other->isApproved()));
        if (! $supersede || count($approved) !== count($overlapping) || ! $this->canSupersede($rate, $approved)) {
            $this->throwOverlap($overlapping);
        }
    }

    /**
     * @param  list<TaxRate>  $approved
     */
    private function canSupersede(TaxRate $rate, array $approved): bool
    {
        if (count($approved) !== 1) {
            return false;
        }
        $previous = $approved[0];
        $from = $this->dateString($rate->effective_from);
        $to = $rate->effective_to !== null ? $this->dateString($rate->effective_to) : null;
        $previousTo = $previous->effective_to?->toDateString();

        return $previous->effective_from->toDateString() < $from && ($to === null || ($previousTo !== null && $previousTo <= $to));
    }

    /**
     * @param  list<TaxRate>  $approved
     */
    private function closePredecessor(TaxRate $rate, array $approved): void
    {
        if (! $this->canSupersede($rate, $approved)) {
            $this->throwOverlap($approved);
        }

        $previous = $approved[0];
        $newEnd = CarbonImmutable::parse($this->dateString($rate->effective_from))->subDay()->toDateString();
        $lastUse = $this->usage->lastDocumentDateForRate((int) $previous->id);
        if ($lastUse !== null && $lastUse > $newEnd) {
            throw new BusinessRuleException('TAX_RATE_IN_USE', "The current rate was applied to documents dated {$lastUse}, after the new rate would start.", ['last_used_on' => $lastUse], 409);
        }

        $previous->effective_to = Carbon::parse($newEnd);
        $this->auditLogger->recordModelChanges('tax_rate_superseded', 'tax', $previous, "Superseded by tax rate {$rate->ulid}");
        $previous->save();
    }

    private function assertApprovedRateChange(TaxRate $rate, User $user, ?string $originalEnd): void
    {
        $locked = array_values(array_filter(['rate', 'effective_from'], fn (string $field): bool => $rate->isDirty($field)));
        if ($locked !== []) {
            throw new BusinessRuleException('TAX_RATE_APPROVED', 'The rate and start date of an approved tax rate cannot change. Enter a new rate instead.', ['fields' => $locked], 409);
        }

        if (! $rate->isDirty('effective_to')) {
            return;
        }
        if (! $user->hasPermission('tax.rates.approve')) {
            throw new BusinessRuleException('FORBIDDEN', 'Changing the end date of an approved tax rate requires the tax.rates.approve permission.', status: 403);
        }

        $newEnd = $rate->effective_to !== null ? $this->dateString($rate->effective_to) : null;
        $lastUse = $this->usage->lastDocumentDateForRate((int) $rate->id);
        if ($newEnd !== null && $lastUse !== null && $lastUse > $newEnd) {
            throw new BusinessRuleException('TAX_RATE_IN_USE', "This rate was applied to documents dated up to {$lastUse}; it cannot end earlier.", ['last_used_on' => $lastUse], 409);
        }

        $extended = $newEnd === null || ($originalEnd !== null && $newEnd > $originalEnd);
        if ($extended && ($overlapping = $this->overlapping($rate)) !== []) {
            $this->throwOverlap($overlapping);
        }
        if ($extended && $originalEnd !== null) {
            $tail = $this->usage->documentsInWindow((int) $rate->tax_category_id, CarbonImmutable::parse($originalEnd)->addDay()->toDateString(), $newEnd);
            if ($tail !== []) {
                throw new BusinessRuleException('TAX_PERIOD_HAS_DOCUMENTS', 'Documents of this tax category already exist in the extended period; extending the rate would change how they reproduce.', $tail, 409);
            }
        }
    }

    private function assertNoDocumentsInWindow(TaxRate $rate): void
    {
        $documents = $this->usage->documentsInWindow(
            (int) $rate->tax_category_id,
            $this->dateString($rate->effective_from),
            $rate->effective_to !== null ? $this->dateString($rate->effective_to) : null,
        );
        if ($documents !== []) {
            throw new BusinessRuleException('TAX_PERIOD_HAS_DOCUMENTS', 'Documents of this tax category already exist in the period of this rate. Rates cannot be backdated over existing documents.', $documents, 409);
        }
    }

    /**
     * Posting needs the tax type's GL accounts; approving a rate without them would only fail
     * later, at posting time.
     */
    private function assertTypeAccounts(TaxType $type): void
    {
        $missing = [];
        if (in_array($type->applies_to, ['sales', 'both'], true) && $type->output_account_id === null) {
            $missing[] = 'output_account';
        }
        if (in_array($type->applies_to, ['purchases', 'both'], true) && $type->is_recoverable && $type->input_account_id === null) {
            $missing[] = 'input_account';
        }
        if ($missing !== []) {
            throw new BusinessRuleException('TAX_ACCOUNT_MISSING', "Tax type {$type->code} has no GL account for: ".implode(', ', $missing).'.', ['missing' => $missing]);
        }
    }

    private function assertDates(TaxRate $rate): void
    {
        if ($rate->effective_to !== null && $this->dateString($rate->effective_to) < $this->dateString($rate->effective_from)) {
            throw new BusinessRuleException('INVALID_EFFECTIVE_DATES', 'The end date cannot be before the start date.');
        }
    }

    /**
     * @param  list<TaxRate>  $overlapping
     */
    private function throwOverlap(array $overlapping): never
    {
        throw new BusinessRuleException('TAX_RATE_PERIOD_OVERLAP', 'Another rate of this tax type and category covers part of the same period.', [
            'conflicting_rates' => array_map(fn (TaxRate $rate): array => [
                'id' => $rate->ulid,
                'effective_from' => $rate->effective_from->toDateString(),
                'effective_to' => $rate->effective_to?->toDateString(),
                'status' => $rate->isApproved() ? 'approved' : 'pending',
            ], $overlapping),
        ], 409);
    }

    private function dateString(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : CarbonImmutable::parse((string) $value)->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(TaxRate $rate): array
    {
        return [
            'tax_type_id' => $rate->tax_type_id,
            'tax_category_id' => $rate->tax_category_id,
            'rate' => (string) $rate->rate,
            'effective_from' => $this->dateString($rate->effective_from),
            'effective_to' => $rate->effective_to !== null ? $this->dateString($rate->effective_to) : null,
            'legal_reference' => $rate->legal_reference,
        ];
    }
}
