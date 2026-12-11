<?php

namespace App\Modules\Core\Support;

use App\Modules\Core\Database\SchemaMacros;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;

/**
 * Exact decimal arithmetic for money, quantities and costs.
 *
 * PHP floats are never used for business values. Values travel as numeric strings
 * (as returned by MySQL DECIMAL columns) and are calculated with brick/math.
 * Rounding is HALF_UP at the column scale defined in SchemaMacros.
 */
final class Decimal
{
    public static function of(BigNumber|int|string|null $value): BigDecimal
    {
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        return BigDecimal::of($value);
    }

    /** Round to currency precision (2 dp). */
    public static function money(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(SchemaMacros::AMOUNT_SCALE, RoundingMode::HalfUp);
    }

    /** Round to quantity precision (4 dp). */
    public static function quantity(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(SchemaMacros::QUANTITY_SCALE, RoundingMode::HalfUp);
    }

    /** Round to unit-cost precision (6 dp). */
    public static function cost(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(SchemaMacros::COST_SCALE, RoundingMode::HalfUp);
    }

    /** Round an inventory value (4 dp, matches DECIMAL(20,4) value columns). */
    public static function value(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(4, RoundingMode::HalfUp);
    }

    /**
     * @param  iterable<BigNumber|int|string|null>  $values
     */
    public static function sum(iterable $values): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($values as $value) {
            $total = $total->plus(self::of($value));
        }

        return $total;
    }

    public static function divide(BigNumber|int|string $dividend, BigNumber|int|string $divisor, int $scale): BigDecimal
    {
        return self::of($dividend)->dividedBy(self::of($divisor), $scale, RoundingMode::HalfUp);
    }

    public static function equals(BigNumber|int|string|null $left, BigNumber|int|string|null $right): bool
    {
        return self::of($left)->compareTo(self::of($right)) === 0;
    }
}
