<?php

namespace Tests\Feature;

use App\Enums\ForecastState;
use App\Forecasting\BaselineCalculator;
use App\Models\Forecast;
use Tests\LabTestCase;

/**
 * Hourly pink windows in Africa/Dar_es_Salaam (UTC+3). 09:xx Dar = 06:xx UTC.
 */
class HourlySlotRulesTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules(['H_PINK_20_22', 'H_PINK_02_03', 'H_PINK_38_39', 'H_PINK_41_AFTER_QUIET']);
    }

    private function slot(string $rule): Forecast
    {
        return Forecast::query()->where('rule_code', $rule)->orderBy('window_starts_at')->firstOrFail();
    }

    public function test_next_slot_is_issued_before_it_opens_in_the_experiment_timezone(): void
    {
        $this->heartbeat('2026-03-06T06:10:00Z');

        $slot = $this->slot('H_PINK_20_22');
        $this->assertSame('2026-03-06T06:20:00Z', $slot->window_starts_at->toIso8601ZuluString());
        $this->assertSame('2026-03-06T06:23:00Z', $slot->window_ends_at->toIso8601ZuluString(), 'Includes the whole final minute 22');
        $this->assertSame('Africa/Dar_es_Salaam', $slot->ruleVersion->params['timezone']);
        $this->assertLessThan($slot->window_starts_at, $slot->issued_at);

        $next = $this->slot('H_PINK_02_03');
        $this->assertSame('2026-03-06T07:02:00Z', $next->window_starts_at->toIso8601ZuluString(), '10:02 Dar is next after 09:10');
    }

    public function test_slot_scoring_hit_and_miss(): void
    {
        $this->heartbeats('2026-03-06T06:19:30Z', '2026-03-06T06:23:15Z');
        $this->ending('pink', '2026-03-06T06:22:59.900Z', '10.00');
        $this->heartbeats('2026-03-06T06:23:05Z', '2026-03-06T06:23:15Z');

        $this->assertSame(ForecastState::Hit, $this->slot('H_PINK_20_22')->state);
    }

    public function test_minute_41_requires_fully_observed_pink_free_38_39(): void
    {
        $this->heartbeats('2026-03-06T06:37:50Z', '2026-03-06T06:40:20Z');

        $slot = Forecast::query()->where('rule_code', 'H_PINK_41_AFTER_QUIET')->sole();
        $this->assertSame('2026-03-06T06:41:00Z', $slot->window_starts_at->toIso8601ZuluString());
        $this->assertSame(0, $slot->features['quiet_window_pinks']);

        $this->heartbeats('2026-03-06T06:40:25Z', '2026-03-06T06:42:15Z');
        $this->assertSame(ForecastState::Miss, $slot->refresh()->state);
        $this->assertSame(ForecastState::Miss, $this->slot('H_PINK_38_39')->state, 'The original 38–39 miss is recorded');
    }

    public function test_minute_41_is_not_issued_after_a_pink_in_38_39(): void
    {
        $this->heartbeats('2026-03-06T06:37:50Z', '2026-03-06T06:38:30Z');
        $this->ending('pink', '2026-03-06T06:38:31Z', '25.00');
        $this->heartbeats('2026-03-06T06:38:35Z', '2026-03-06T06:40:30Z');

        $this->assertSame(0, Forecast::query()->where('rule_code', 'H_PINK_41_AFTER_QUIET')->count());
        $this->assertSame(ForecastState::Hit, $this->slot('H_PINK_38_39')->state);
    }

    public function test_minute_41_is_skipped_when_38_39_coverage_is_incomplete(): void
    {
        $this->heartbeats('2026-03-06T06:37:50Z', '2026-03-06T06:38:20Z');
        $this->heartbeats('2026-03-06T06:39:10Z', '2026-03-06T06:40:30Z');

        $this->assertSame(0, Forecast::query()->where('rule_code', 'H_PINK_41_AFTER_QUIET')->count());
        $this->assertSame(ForecastState::Unscored, $this->slot('H_PINK_38_39')->state);
    }

    public function test_clock_baseline_counts_only_fully_observed_windows_and_applies_condition(): void
    {
        $this->heartbeats('2026-03-06T06:00:00Z', '2026-03-06T06:10:00Z');
        $this->ending('pink-a', '2026-03-06T06:02:30Z', '12.00');
        $this->ending('pink-b', '2026-03-06T06:07:30Z', '12.00');
        $stream = $this->stream();
        $calculator = app(BaselineCalculator::class);
        $from = $this->at('2026-03-06T06:00:00Z');
        $to = $this->at('2026-03-06T06:10:00Z');

        $oneMinute = $calculator->clockWindows($stream->id, $from, $to, 1, ['type' => 'colour', 'colour' => 'pink']);
        $this->assertSame(10, $oneMinute['windows']);
        $this->assertSame(2, $oneMinute['hits']);

        $threeMinute = $calculator->clockWindows($stream->id, $from, $to, 3, ['type' => 'colour', 'colour' => 'pink']);
        $this->assertSame(8, $threeMinute['windows']);
        $this->assertSame(6, $threeMinute['hits']);

        $conditional = $calculator->clockWindows($stream->id, $from, $to, 1, ['type' => 'colour', 'colour' => 'pink'], ['type' => 'no_pink_before', 'offset_minutes' => 3, 'length_minutes' => 2]);
        // Candidates 06:03..06:09; 06:04 and 06:05 (pink-a in their control window) and 06:09 (pink-b) are excluded.
        $this->assertSame(4, $conditional['windows']);
        $this->assertSame(1, $conditional['hits']);
    }
}
