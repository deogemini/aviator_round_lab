<?php

namespace Tests\Feature;

use App\Models\EventTimeForecast;
use Tests\LabTestCase;

class EventTimingTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules([]);
    }

    public function test_extrapolates_across_midnight_and_scores_against_first_subsequent_event(): void
    {
        $this->heartbeats('2026-03-07T23:58:50Z', '2026-03-08T00:01:30Z');
        $this->ending('a', '2026-03-07T23:59:00Z', '7.01');
        $this->ending('b', '2026-03-07T23:59:40Z', '8.00');
        $this->ending('exact-7', '2026-03-08T00:00:20Z', '7.00');
        $this->ending('c', '2026-03-08T00:00:50Z', '9.00');
        $this->ending('closer-but-later', '2026-03-08T00:01:00Z', '50.00');

        $forecast = EventTimeForecast::query()->where('second_round_id', $this->roundModel('b')->id)->sole();

        $this->assertSame('2026-03-08T00:00:20.000Z', $forecast->predicted_at->toIso8601ZuluString('millisecond'));
        $this->assertSame('scored', $forecast->state);
        $this->assertSame($this->roundModel('c')->id, $forecast->actual_round_id, '7.00x does not qualify; first subsequent qualifying event is used');
        $this->assertSame(30000, $forecast->error_ms);
    }

    public function test_pairs_spanning_a_feed_gap_are_excluded(): void
    {
        $this->heartbeats('2026-03-07T10:00:00Z', '2026-03-07T10:00:30Z');
        $this->ending('a', '2026-03-07T10:00:10Z', '10.00');
        $this->heartbeats('2026-03-07T10:02:00Z', '2026-03-07T10:02:30Z');
        $this->ending('b', '2026-03-07T10:02:10Z', '10.00');

        $this->assertSame(0, EventTimeForecast::query()->count());
    }

    public function test_forecast_is_unscored_when_the_feed_breaks_before_the_next_event(): void
    {
        $this->heartbeats('2026-03-07T10:00:00Z', '2026-03-07T10:01:00Z');
        $this->ending('a', '2026-03-07T10:00:10Z', '10.00');
        $this->ending('b', '2026-03-07T10:00:40Z', '10.00');
        $this->heartbeats('2026-03-07T10:05:00Z', '2026-03-07T10:05:10Z');

        $this->assertSame('unscored', EventTimeForecast::query()->sole()->state);
    }

    public function test_baseline_uses_median_of_previous_gap_free_intervals_on_same_events(): void
    {
        $this->heartbeats('2026-03-07T10:00:00Z', '2026-03-07T10:03:00Z');
        $times = ['10:00:00', '10:00:10', '10:00:30', '10:01:00', '10:01:20', '10:02:30'];

        foreach ($times as $i => $time) {
            $this->ending("e{$i}", "2026-03-07T{$time}Z", '12.00');
        }

        $forecast = EventTimeForecast::query()->where('second_round_id', $this->roundModel('e4')->id)->sole();
        // Intervals up to e4: 10, 20, 30, 20 → median 20 s. Extrapolation: e4 + 20 s.
        $this->assertSame(4, $forecast->baseline_interval_n);
        $this->assertSame('2026-03-07T10:01:40Z', $forecast->baseline_predicted_at->toIso8601ZuluString());
        $this->assertSame('2026-03-07T10:01:40Z', $forecast->predicted_at->toIso8601ZuluString());
        $this->assertSame(50000, $forecast->error_ms);
        $this->assertSame(50000, $forecast->baseline_error_ms);

        $early = EventTimeForecast::query()->where('second_round_id', $this->roundModel('e1')->id)->sole();
        $this->assertNull($early->baseline_predicted_at, 'Fewer than 3 prior intervals: baseline unavailable');
    }
}
