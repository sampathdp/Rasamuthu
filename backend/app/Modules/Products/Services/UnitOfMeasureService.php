<?php

namespace App\Modules\Products\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Database\ReferenceGuard;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for units of measure.
 *
 * Generic conversions (UnitConversionService) use uom_category and ratio_to_category_base.
 * Once a unit is referenced anywhere these fields are locked so future conversions keep the
 * meaning they had when the referencing records were created. Ratios always come from the
 * user; none are derived or assumed.
 */
class UnitOfMeasureService
{
    /** Fields that define how the unit converts. */
    private const CONVERSION_FIELDS = ['uom_category', 'ratio_to_category_base', 'is_category_base'];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly ReferenceGuard $references,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): UnitOfMeasure
    {
        return DB::transaction(function () use ($data): UnitOfMeasure {
            $unit = new UnitOfMeasure($data + ['is_active' => true, 'is_category_base' => false]);
            $this->assertConsistentBase($unit);
            $unit->save();
            $unit->refresh();
            $this->auditLogger->record('unit_of_measure_created', 'master_data', $unit, newValues: $unit->only(array_keys($data)));

            return $unit;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(UnitOfMeasure $unit, array $data): UnitOfMeasure
    {
        return DB::transaction(function () use ($unit, $data): UnitOfMeasure {
            $unit->fill($data);
            $changedConversion = array_values(array_filter(self::CONVERSION_FIELDS, fn (string $field): bool => $unit->isDirty($field)
                && ! ($field === 'ratio_to_category_base' && Decimal::of($unit->getOriginal($field))->isEqualTo(Decimal::of($unit->getAttribute($field))))));

            if ($changedConversion !== [] && $this->references->isReferenced('units_of_measure', (int) $unit->id)) {
                throw new BusinessRuleException('UNIT_IN_USE', "Unit {$unit->code} is in use; its category and conversion ratio can no longer change.", ['fields' => $changedConversion], 409);
            }
            $this->assertConsistentBase($unit);

            if ($unit->isDirty()) {
                $this->auditLogger->recordModelChanges('unit_of_measure_updated', 'master_data', $unit);
                $unit->save();
            }

            return $unit;
        });
    }

    public function setActive(UnitOfMeasure $unit, bool $active): UnitOfMeasure
    {
        return DB::transaction(function () use ($unit, $active): UnitOfMeasure {
            if ($unit->is_active === $active) {
                return $unit;
            }
            $unit->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'unit_of_measure_activated' : 'unit_of_measure_deactivated', 'master_data', $unit);
            $unit->save();

            return $unit;
        });
    }

    /**
     * Deletes a unit nothing references (the table has no soft deletes).
     */
    public function delete(UnitOfMeasure $unit): void
    {
        DB::transaction(function () use ($unit): void {
            $usedIn = $this->references->usages('units_of_measure', (int) $unit->id);
            if ($usedIn !== []) {
                throw new BusinessRuleException('RECORD_IN_USE', "Unit {$unit->code} is in use and cannot be deleted. Deactivate it instead.", ['used_in' => $usedIn], 409);
            }

            $this->auditLogger->record('unit_of_measure_deleted', 'master_data', $unit, $unit->only(['code', 'name', 'uom_category', 'ratio_to_category_base']));
            $unit->delete();
        });
    }

    /**
     * A category has at most one base unit, and the base unit's ratio is exactly 1.
     */
    private function assertConsistentBase(UnitOfMeasure $unit): void
    {
        if (! $unit->is_category_base) {
            return;
        }

        if (! Decimal::of($unit->ratio_to_category_base)->isEqualTo(1)) {
            throw new BusinessRuleException('UNIT_BASE_RATIO_INVALID', 'The base unit of a category must have a ratio of exactly 1.');
        }

        $otherBase = UnitOfMeasure::query()
            ->where('uom_category', $unit->uom_category)
            ->where('is_category_base', true)
            ->when($unit->exists, fn ($query) => $query->whereKeyNot($unit->id))
            ->value('code');
        if ($otherBase !== null) {
            throw new BusinessRuleException('UNIT_CATEGORY_BASE_EXISTS', "Category {$unit->uom_category} already has a base unit ({$otherBase}).");
        }
    }
}
