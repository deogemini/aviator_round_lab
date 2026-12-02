<?php

namespace Tests\Unit;

use App\Support\Stats;
use PHPUnit\Framework\TestCase;

class StatsTest extends TestCase
{
    public function test_percentiles_interpolate(): void
    {
        $this->assertSame(3.0, Stats::median([5, 1, 3]));
        $this->assertSame(2.5, Stats::median([1, 2, 3, 4]));
        $this->assertSame(1.75, Stats::percentile([1, 2, 3, 4], 25));
        $this->assertNull(Stats::median([]));
    }

    public function test_rate_handles_zero_denominator(): void
    {
        $this->assertNull(Stats::rate(0, 0));
        $this->assertSame(0.25, Stats::rate(1, 4));
    }

    public function test_standard_deviation(): void
    {
        $this->assertNull(Stats::stdDev([1]));
        $this->assertEqualsWithDelta(1.0, Stats::stdDev([1, 2, 3]), 1e-9);
    }
}
