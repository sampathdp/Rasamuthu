<?php

namespace Tests\Unit;

use App\Modules\Core\Support\Decimal;
use PHPUnit\Framework\TestCase;

class DecimalTest extends TestCase
{
    public function test_money_rounds_half_up_to_two_places_without_float_error(): void
    {
        $this->assertSame('0.30', (string) Decimal::money(Decimal::of('0.1')->plus('0.2')));
        $this->assertSame('1.01', (string) Decimal::money('1.005'));
        $this->assertSame('-1.01', (string) Decimal::money('-1.005'));
        $this->assertSame('100000000000000.00', (string) Decimal::money('99999999999999.995'));
    }

    public function test_sum_and_equality_are_exact(): void
    {
        $this->assertSame('0.3', (string) Decimal::sum(['0.1', '0.1', '0.1']));
        $this->assertTrue(Decimal::equals('10.50', '10.5'));
        $this->assertFalse(Decimal::equals('10.50', '10.51'));
    }

    public function test_scales_match_the_database_columns(): void
    {
        $this->assertSame('3.3333', (string) Decimal::quantity('3.33333'));
        $this->assertSame('0.333333', (string) Decimal::cost(Decimal::divide('1', '3', 6)));
    }
}
