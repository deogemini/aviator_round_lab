<?php

namespace Tests\Feature;

use App\Enums\Colour;
use App\Enums\FeedEventType;
use App\Forecasting\RoundHistory;
use App\Models\Forecast;
use App\Models\NextRoundEstimate;
use App\Models\Round;
use Tests\LabTestCase;

/**
 * Forecasts and features must only use information available at issue time, even when later
 * rounds already exist in the database (e.g. a replay loaded out of order).
 */
class FutureDataGuardTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
    }

    private function plantRound(string $id, string $endedAt, string $multiplier, ?string $receivedAt = null, int $durationMs = 5000): Round
    {
        $stream = $this->stream();
        $end = $this->at($endedAt);

        return Round::query()->create([
            'stream_id' => $stream->id,
            'external_round_id' => $id,
            'state' => Round::STATE_CLOSED,
            'provider_started_at' => $end->subMilliseconds($durationMs),
            'provider_ended_at' => $end,
            'received_ended_at' => $this->at($receivedAt ?? $endedAt),
            'final_multiplier' => $multiplier,
            'colour' => Colour::fromMultiplier($multiplier),
            'duration_ms' => $durationMs,
            'rules_evaluated_at' => now(),
        ]);
    }

    public function test_round_history_excludes_later_rounds_and_rounds_not_yet_received(): void
    {
        $trigger = $this->round('t', '2026-03-05T10:00:00Z', 2, '2.50');
        $this->plantRound('future', '2026-03-05T10:05:00Z', '3.00');
        $this->plantRound('earlier-but-late', '2026-03-05T09:59:59Z', '3.00', receivedAt: '2026-03-05T10:10:00Z');

        $history = RoundHistory::upTo($trigger, $trigger->received_ended_at);
        $ids = $history->rounds()->pluck('external_round_id')->all();

        $this->assertSame(['t'], $ids);
    }

    public function test_streak_rules_ignore_purples_that_appear_later_in_the_database(): void
    {
        $this->heartbeats('2026-03-05T09:59:50Z', '2026-03-05T10:00:50Z');
        $this->round('b0', '2026-03-05T10:00:00Z', 2, '1.50');
        foreach (range(1, 4) as $i) {
            $this->plantRound("future-{$i}", sprintf('2026-03-05T11:00:%02dZ', $i * 10), '3.00');
        }

        $this->round('p1', '2026-03-05T10:00:10Z', 2, '2.50');

        $this->assertSame(0, Forecast::query()->where('rule_code', 'S3_FIVE_PURPLES')->count());
    }

    public function test_duration_estimate_sample_excludes_future_rounds(): void
    {
        $this->sequenceOfRounds('h', '2026-03-05T10:00:00Z', array_fill(0, 12, '1.50'));
        foreach (range(1, 30) as $i) {
            $this->plantRound("future-{$i}", sprintf('2026-03-06T10:%02d:00Z', $i), '1.50', durationMs: 99000);
        }

        $this->round('trigger', '2026-03-05T10:02:00Z', 2, '1.50');

        $estimate = NextRoundEstimate::query()->where('after_round_id', $this->roundModel('trigger')->id)->sole();
        $this->assertSame(13, $estimate->historical_n);
        $this->assertSame(2000, $estimate->historical_median_ms);
    }

    public function test_forecast_issue_time_is_the_arrival_of_the_closing_event(): void
    {
        $this->send(FeedEventType::RoundEnded, 'p', '2026-03-05T10:00:05Z', '15.00', receivedAt: '2026-03-05T10:00:06.500Z');

        $forecast = Forecast::query()->where('rule_code', 'A_PINK')->sole();
        $this->assertSame('2026-03-05T10:00:06.500Z', $forecast->issued_at->toIso8601ZuluString('millisecond'));
        $this->assertLessThan($forecast->window_starts_at, $forecast->issued_at);
    }
}
