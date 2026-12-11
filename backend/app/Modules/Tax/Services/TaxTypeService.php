<?php

namespace App\Modules\Tax\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Tax\Models\TaxType;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for tax types. No tax type is assumed: VAT and SSCL are seeded without rates,
 * and any other type is entered by the business.
 *
 * Once a document has used a rate of the type, the settings that decide how its tax was
 * calculated (code, applies_to, calculation_order, is_compound, is_recoverable) are locked, so
 * the stored calculation stays reproducible from the configuration. GL accounts may change:
 * they only affect future postings.
 */
class TaxTypeService
{
    private const CALCULATION_FIELDS = ['code', 'applies_to', 'calculation_order', 'is_compound', 'is_recoverable'];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly TaxUsageInspector $usage,
        private readonly TaxCalculator $calculator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TaxType
    {
        return DB::transaction(function () use ($data): TaxType {
            $type = TaxType::query()->create($data + ['is_active' => true])->refresh();
            $this->auditLogger->record('tax_type_created', 'tax', $type, newValues: $type->only(array_keys($data)));

            return $type;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(TaxType $type, array $data): TaxType
    {
        return DB::transaction(function () use ($type, $data): TaxType {
            /** @var TaxType $type */
            $type = TaxType::query()->lockForUpdate()->findOrFail($type->id);
            $type->fill($data);

            $locked = array_values(array_filter(self::CALCULATION_FIELDS, fn (string $field): bool => $type->isDirty($field)));
            if ($locked !== [] && $this->usage->typeIsUsed((int) $type->id)) {
                throw new BusinessRuleException('TAX_TYPE_IN_USE', "Tax type {$type->code} has been applied to documents; its calculation settings can no longer change.", ['fields' => $locked], 409);
            }
            if ($locked !== [] && ($drafts = $this->usage->draftsWithType((int) $type->id)) > 0) {
                throw new BusinessRuleException('TAX_TYPE_USED_BY_DRAFTS', "{$drafts} draft invoice(s) carry tax type {$type->code}.", ['draft_invoices' => $drafts], 409);
            }

            if ($type->isDirty()) {
                $this->auditLogger->recordModelChanges('tax_type_updated', 'tax', $type);
                $type->save();
                $this->calculator->flushCache();
            }

            return $type;
        });
    }

    public function setActive(TaxType $type, bool $active): TaxType
    {
        return DB::transaction(function () use ($type, $active): TaxType {
            /** @var TaxType $type */
            $type = TaxType::query()->lockForUpdate()->findOrFail($type->id);
            if ($type->is_active === $active) {
                return $type;
            }
            if (! $active && ($drafts = $this->usage->draftsWithType((int) $type->id)) > 0) {
                throw new BusinessRuleException('TAX_TYPE_USED_BY_DRAFTS', "{$drafts} draft invoice(s) carry tax type {$type->code}. Post or cancel them first.", ['draft_invoices' => $drafts], 409);
            }

            $type->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'tax_type_activated' : 'tax_type_deactivated', 'tax', $type);
            $type->save();
            $this->calculator->flushCache();

            return $type;
        });
    }
}
