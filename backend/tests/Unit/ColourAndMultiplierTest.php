<?php

namespace Tests\Unit;

use App\Enums\Colour;
use App\Support\Multiplier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ColourAndMultiplierTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: Colour}>
     */
    public static function boundaries(): array
    {
        return [
            '1.00 is blue' => ['1.00', Colour::Blue],
            '1 is blue' => ['1', Colour::Blue],
            '1.99 is blue' => ['1.99', Colour::Blue],
            '1.999 displayed as 1.99 is blue' => ['1.999', Colour::Blue],
            '2.00 is purple' => ['2.00', Colour::Purple],
            '2 is purple' => ['2', Colour::Purple],
            '9.99 is purple' => ['9.99', Colour::Purple],
            '9.999 displayed as 9.99 is purple' => ['9.999', Colour::Purple],
            '10.00 is pink' => ['10.00', Colour::Pink],
            '10 is pink' => ['10', Colour::Pink],
            '10000.00 is pink' => ['10000.00', Colour::Pink],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_colour_boundaries_use_decimal_arithmetic(string $multiplier, Colour $expected): void
    {
        $this->assertSame($expected, Colour::fromMultiplier($multiplier));
    }

    public function test_float_representation_problems_do_not_affect_classification(): void
    {
        // 0.1 + 0.2 style float error would misclassify 2.00 computed as 1.9999999; decimal strings do not.
        $this->assertSame(Colour::Purple, Colour::fromMultiplier(bcadd('1.10', '0.90', 2)));
    }

    public function test_invalid_multipliers_are_rejected(): void
    {
        foreach (['0.99', '-1', 'abc', '', '1,50', '1.5x'] as $invalid) {
            $this->assertFalse(Multiplier::isValid($invalid), $invalid);
        }

        $this->expectException(InvalidArgumentException::class);
        Multiplier::normalize('0.50');
    }

    public function test_exact_decimal_equality(): void
    {
        $this->assertTrue(Multiplier::equals('11', '11.00'));
        $this->assertTrue(Multiplier::equals('11.0', '11.00'));
        $this->assertTrue(Multiplier::equals('11.009', '11.00'));
        $this->assertFalse(Multiplier::equals('11.01', '11.00'));
        $this->assertFalse(Multiplier::equals('10.99', '11.00'));
    }

    public function test_membership_and_thresholds(): void
    {
        $list = ['1.43', '1.13', '1.00'];

        $this->assertTrue(Multiplier::in('1.430', $list));
        $this->assertTrue(Multiplier::in('1', $list));
        $this->assertFalse(Multiplier::in('1.44', $list));
        $this->assertTrue(Multiplier::atLeast('50.00', '50'));
        $this->assertFalse(Multiplier::atLeast('49.99', '50.00'));
    }
}
