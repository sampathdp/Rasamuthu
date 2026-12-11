<?php

namespace App\Modules\Products\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductUnit;
use App\Modules\Products\Models\UnitOfMeasure;

/**
 * Converts document quantities to the product's base unit.
 *
 * Resolution order: the base unit itself (factor 1) -> a product-specific conversion
 * (product_units) -> a generic same-category conversion (e.g. G -> KG via units_of_measure).
 */
class UnitConversionService
{
    public function factorToBase(Product $product, int $unitId): string
    {
        if ($unitId === (int) $product->base_unit_id) {
            return '1';
        }

        $productUnit = ProductUnit::query()
            ->where('product_id', $product->id)
            ->where('unit_id', $unitId)
            ->value('factor_to_base');
        if ($productUnit !== null) {
            return (string) $productUnit;
        }

        $units = UnitOfMeasure::query()->whereIn('id', [$unitId, $product->base_unit_id])->get()->keyBy('id');
        $from = $units->get($unitId);
        $base = $units->get($product->base_unit_id);

        if ($from !== null && $base !== null && $from->uom_category === $base->uom_category) {
            return (string) Decimal::divide($from->ratio_to_category_base, $base->ratio_to_category_base, 8);
        }

        throw new BusinessRuleException('UNIT_NOT_CONVERTIBLE', "No conversion from the selected unit to the base unit of {$product->code}.");
    }

    public function toBaseQuantity(Product $product, int $unitId, string $quantity): string
    {
        return (string) Decimal::quantity(Decimal::of($quantity)->multipliedBy($this->factorToBase($product, $unitId)));
    }
}
