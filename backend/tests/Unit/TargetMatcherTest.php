<?php

namespace Tests\Unit;

use App\Forecasting\TargetMatcher;
use PHPUnit\Framework\TestCase;

class TargetMatcherTest extends TestCase
{
    /**
     * @param  array<int, string>  $values
     * @return array<int, array{multiplier: string}>
     */
    private function rounds(array $values): array
    {
        return array_map(fn ($m) => ['multiplier' => $m], $values);
    }

    public function test_colour_target_returns_first_matching_index(): void
    {
        $result = TargetMatcher::evaluate(['type' => 'colour', 'colour' => 'pink'], $this->rounds(['1.20', '10.00', '12.00']));

        $this->assertTrue($result['hit']);
        $this->assertSame(1, $result['matched_index']);
    }

    public function test_at_least_includes_the_threshold(): void
    {
        $this->assertTrue(TargetMatcher::evaluate(['type' => 'at_least', 'value' => '50.00'], $this->rounds(['50.00']))['hit']);
        $this->assertFalse(TargetMatcher::evaluate(['type' => 'at_least', 'value' => '50.00'], $this->rounds(['49.99']))['hit']);
    }

    public function test_above_is_strict(): void
    {
        $this->assertFalse(TargetMatcher::evaluate(['type' => 'above', 'value' => '20.00'], $this->rounds(['20.00']))['hit']);
        $this->assertTrue(TargetMatcher::evaluate(['type' => 'above', 'value' => '20.00'], $this->rounds(['20.01']))['hit']);
        $this->assertFalse(TargetMatcher::evaluate(['type' => 'above', 'value' => '4.00'], $this->rounds(['4.00']))['hit']);
    }

    public function test_colour_counts_require_exact_counts_and_no_other_colours(): void
    {
        $target = ['type' => 'colour_counts', 'counts' => ['purple' => 3, 'blue' => 3]];

        $this->assertTrue(TargetMatcher::evaluate($target, $this->rounds(['2.00', '1.00', '3.00', '1.50', '9.99', '1.99']))['hit']);
        $this->assertFalse(TargetMatcher::evaluate($target, $this->rounds(['2.00', '1.00', '3.00', '1.50', '9.99', '10.00']))['hit']);
        $this->assertFalse(TargetMatcher::evaluate($target, $this->rounds(['2.00', '2.00', '2.00', '2.00', '1.00', '1.00']))['hit']);
    }

    public function test_empty_window_is_not_a_hit(): void
    {
        $this->assertFalse(TargetMatcher::evaluate(['type' => 'colour', 'colour' => 'pink'], [])['hit']);
    }
}
