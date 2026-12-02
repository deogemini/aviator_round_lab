<?php

namespace Tests\Unit;

use App\Enums\FeedEventType;
use App\Feeds\DemoFeed;
use App\Feeds\DemoRoundGenerator;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class DemoGeneratorTest extends TestCase
{
    public function test_same_seed_produces_identical_rounds(): void
    {
        $a = new DemoRoundGenerator(42, 'room');
        $b = new DemoRoundGenerator(42, 'room');

        for ($i = 0; $i < 200; $i++) {
            $this->assertSame($a->round($i), $b->round($i));
        }
    }

    public function test_different_seed_or_room_changes_outcomes(): void
    {
        $base = array_map(fn ($i) => (new DemoRoundGenerator(42, 'room'))->crashMultiplier($i), range(0, 50));
        $otherSeed = array_map(fn ($i) => (new DemoRoundGenerator(43, 'room'))->crashMultiplier($i), range(0, 50));
        $otherRoom = array_map(fn ($i) => (new DemoRoundGenerator(42, 'other'))->crashMultiplier($i), range(0, 50));

        $this->assertNotSame($base, $otherSeed);
        $this->assertNotSame($base, $otherRoom);
    }

    public function test_outcomes_are_valid_two_decimal_multipliers_with_expected_distribution(): void
    {
        $generator = new DemoRoundGenerator(7, 'dist');
        $n = 20000;
        $atLeast2 = 0;
        $atLeast10 = 0;

        for ($i = 0; $i < $n; $i++) {
            $m = $generator->crashMultiplier($i);
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $m);
            $this->assertTrue(Multiplier::atLeast($m, '1.00'));
            $atLeast2 += Multiplier::atLeast($m, '2.00') ? 1 : 0;
            $atLeast10 += Multiplier::atLeast($m, '10.00') ? 1 : 0;
        }

        // P(>= x) = 0.97 / x for this generator.
        $this->assertEqualsWithDelta(0.485, $atLeast2 / $n, 0.02);
        $this->assertEqualsWithDelta(0.097, $atLeast10 / $n, 0.01);
    }

    public function test_round_outcome_depends_only_on_its_index(): void
    {
        $generator = new DemoRoundGenerator(99, 'room');
        $forward = array_map(fn ($i) => $generator->round($i), range(0, 20));
        $backward = array_reverse(array_map(fn ($i) => $generator->round($i), range(20, 0, -1)));

        $this->assertSame($forward, $backward);
    }

    public function test_feed_emits_heartbeats_start_ticks_and_end_in_order(): void
    {
        $start = CarbonImmutable::parse('2026-05-01T10:00:00Z');
        $feed = new DemoFeed(new DemoRoundGenerator(1, 'r'), 'r', 0, $start, 3);
        $events = iterator_to_array($feed->events(), false);

        $types = array_map(fn ($e) => $e->type, $events);
        $this->assertSame(3, count(array_filter($types, fn ($t) => $t === FeedEventType::RoundEnded)));
        $this->assertSame(FeedEventType::Heartbeat, $types[0]);

        for ($i = 1; $i < count($events); $i++) {
            $this->assertGreaterThanOrEqual($events[$i - 1]->providerAt, $events[$i]->providerAt);
        }

        $gaps = [];

        for ($i = 1; $i < count($events); $i++) {
            $gaps[] = $events[$i - 1]->providerAt->diffInSeconds($events[$i]->providerAt, true);
        }

        $this->assertLessThan(15, max($gaps), 'Demo feed must keep coverage continuous');
    }

    public function test_in_flight_multiplier_never_exceeds_final(): void
    {
        $this->assertSame('1.00', DemoRoundGenerator::multiplierAt(0, '5.00'));
        $this->assertSame('1.50', DemoRoundGenerator::multiplierAt(60000, '1.50'));
        $this->assertTrue(bccomp(DemoRoundGenerator::multiplierAt(5000, '100.00'), '1.30', 2) >= 0);
    }
}
