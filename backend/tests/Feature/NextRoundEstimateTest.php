<?php

namespace Tests\Feature;

use App\Enums\FeedEventType;
use App\Forecasting\PerformanceReport;
use App\Forecasting\RangeModel;
use App\Models\NextRoundEstimate;
use Tests\LabTestCase;

class NextRoundEstimateTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules([]);
    }

    public function test_insufficient_history_is_reported_not_guessed(): void
    {
        $this->sequenceOfRounds('r', '2026-03-08T10:00:00Z', ['1.50', '2.50']);

        $estimate = NextRoundEstimate::query()->latest('id')->first();
        $this->assertSame(2, $estimate->historical_n);
        $this->assertNull($estimate->historical_median_ms);
        $this->assertNull($estimate->range_baseline);
    }

    public function test_estimate_is_saved_before_the_next_round_binds_and_is_scored_in_seconds(): void
    {
        $durations = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];
        $start = $this->at('2026-03-08T10:00:00Z');

        foreach ($durations as $i => $seconds) {
            $this->round("r{$i}", $start->addSeconds($i * 13)->toIso8601ZuluString(), $seconds, '1.50');
        }

        $estimate = NextRoundEstimate::query()->where('after_round_id', $this->roundModel('r10')->id)->sole();
        $this->assertSame(11, $estimate->historical_n);
        $this->assertSame(6000, $estimate->historical_median_ms);
        $this->assertSame(3500, $estimate->historical_p25_ms);
        $this->assertSame(8500, $estimate->historical_p75_ms);
        $this->assertSame('pending', $estimate->state);

        $next = $this->round('r11', $start->addSeconds(11 * 13)->toIso8601ZuluString(), 4.5, '25.00');

        $estimate->refresh();
        $this->assertSame($next->id, $estimate->target_round_id);
        $this->assertSame('scored', $estimate->state);
        $this->assertSame(4500, $estimate->actual_ms);
        $this->assertSame('FAR', $estimate->actual_category);
        $this->assertLessThan($next->received_started_at, $estimate->issued_at);
    }

    public function test_feed_gap_before_next_start_leaves_estimate_unscored(): void
    {
        $this->sequenceOfRounds('r', '2026-03-08T10:00:00Z', ['1.50', '2.50']);
        $this->round('after-gap', '2026-03-08T10:05:00Z', 3, '1.20');

        $estimate = NextRoundEstimate::query()->where('after_round_id', $this->roundModel('r-1')->id)->sole();
        $this->assertSame('unscored', $estimate->state);
        $this->assertSame('coverage_gap_before_start', $estimate->unscored_reason);
    }

    public function test_next_round_without_a_start_event_leaves_estimate_unscored(): void
    {
        $this->sequenceOfRounds('r', '2026-03-08T10:00:00Z', ['1.50']);
        $this->heartbeats('2026-03-08T10:00:05Z', '2026-03-08T10:00:15Z');
        $this->ending('no-start', '2026-03-08T10:00:16Z', '3.00');

        $estimate = NextRoundEstimate::query()->where('after_round_id', $this->roundModel('r-0')->id)->sole();
        $this->assertSame('unscored', $estimate->state);
        $this->assertSame('next_round_start_not_observed', $estimate->unscored_reason);
    }

    public function test_estimate_issued_after_the_next_round_was_known_is_not_scored(): void
    {
        $this->sequenceOfRounds('r', '2026-03-08T10:00:00Z', ['1.50']);
        // The next start arrives before the previous round's close was received.
        $this->send(FeedEventType::RoundStarted, 'n', '2026-03-08T10:00:08Z', receivedAt: '2026-03-08T10:00:08.100Z');
        $this->send(FeedEventType::RoundEnded, 'late-close', '2026-03-08T10:00:05Z', '1.40', receivedAt: '2026-03-08T10:00:09Z');
        $this->send(FeedEventType::RoundEnded, 'n', '2026-03-08T10:00:12Z', '2.00');

        $late = NextRoundEstimate::query()->where('after_round_id', $this->roundModel('late-close')->id)->sole();
        $this->assertNotSame('scored', $late->state);
    }

    public function test_range_models_and_duration_scorecards_are_separate(): void
    {
        $multipliers = [];
        for ($i = 0; $i < 70; $i++) {
            $multipliers[] = ['1.20', '1.50', '2.50', '1.10', '3.00', '12.00', '1.90'][$i % 7];
        }

        $this->sequenceOfRounds('r', '2026-03-08T10:00:00Z', $multipliers);

        $latest = NextRoundEstimate::query()->latest('id')->first();
        $this->assertEqualsWithDelta(1.0, array_sum($latest->range_baseline), 0.0001);
        $this->assertEqualsWithDelta(1.0, array_sum($latest->range_feature), 0.0001);
        $this->assertEqualsCanonicalizing(['SHORT', 'MEDIUM', 'FAR'], array_keys($latest->range_baseline));
        $this->assertArrayHasKey('streak', $latest->range_feature_context);

        $report = app(PerformanceReport::class)->build($this->stream());
        $this->assertGreaterThan(0, $report['range']['n']);
        $this->assertArrayHasKey('far_precision', $report['range']['models']['feature_model']);
        $this->assertArrayHasKey('seventy_percent_check', $report['range']);
        $this->assertSame('Historical flight-duration estimate', $report['duration']['label']);
        $this->assertGreaterThan(0, $report['duration']['historical_only']['n']);
        $this->assertSame(0.0, $report['duration']['historical_only']['mean_absolute_error_seconds'], 'All flights last 2 s');
    }

    public function test_timing_accuracy_unavailable_when_no_round_has_start_and_end(): void
    {
        foreach (range(0, 5) as $i) {
            $this->heartbeat(sprintf('2026-03-08T10:00:%02dZ', $i * 8));
            $this->ending("e{$i}", sprintf('2026-03-08T10:00:%02dZ', $i * 8 + 4), '1.50');
        }

        $report = app(PerformanceReport::class)->build($this->stream());
        $this->assertSame('Timing accuracy unavailable', $report['duration']['status']);
    }

    public function test_range_category_boundaries(): void
    {
        $this->assertSame('SHORT', RangeModel::category('1.99'));
        $this->assertSame('MEDIUM', RangeModel::category('2.00'));
        $this->assertSame('MEDIUM', RangeModel::category('9.99'));
        $this->assertSame('FAR', RangeModel::category('10.00'));
    }
}
