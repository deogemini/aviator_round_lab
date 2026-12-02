<?php

namespace Tests\Feature;

use App\Enums\DataSource;
use App\Enums\FeedEventType;
use App\Enums\ForecastState;
use App\Feeds\NormalizedFeedEvent;
use App\Models\Forecast;
use Tests\LabTestCase;

class ClockMinuteRulesTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules(['A_PURPLE', 'A_PINK', 'B_11X']);
    }

    private function forecast(string $rule, string $windowStart = '2026-03-02 09:35:00+00'): Forecast
    {
        $query = Forecast::query()->where('rule_code', $rule);

        return $query->count() > 1 ? $query->where('window_starts_at', $windowStart)->sole() : $query->sole();
    }

    public function test_pink_at_093247_targets_0935_to_0936_exclusive(): void
    {
        $this->heartbeats('2026-03-02T09:32:30Z', '2026-03-02T09:32:45Z');
        $this->ending('p', '2026-03-02T09:32:47Z', '14.20');

        $forecast = $this->forecast('A_PINK');
        $this->assertSame('2026-03-02T09:35:00Z', $forecast->window_starts_at->toIso8601ZuluString());
        $this->assertSame('2026-03-02T09:36:00Z', $forecast->window_ends_at->toIso8601ZuluString());
        $this->assertSame(ForecastState::Pending, $forecast->state);
        $this->assertSame(0, Forecast::query()->where('rule_code', 'A_PURPLE')->count());
    }

    public function test_multiple_triggers_for_the_same_minute_give_one_forecast_with_all_triggers(): void
    {
        $this->ending('p1', '2026-03-02T09:32:05Z', '10.00');
        $this->ending('p2', '2026-03-02T09:32:40Z', '55.00');

        $forecast = $this->forecast('A_PINK');
        $this->assertSame(2, $forecast->triggers()->count());
    }

    public function test_purple_and_pink_are_scored_separately(): void
    {
        $this->ending('a', '2026-03-02T09:32:05Z', '2.00');
        $this->ending('b', '2026-03-02T09:32:10Z', '10.00');

        $this->assertSame('purple', $this->forecast('A_PURPLE')->target['colour']);
        $this->assertSame('pink', $this->forecast('A_PINK')->target['colour']);
    }

    public function test_minute_hour_and_day_rollover(): void
    {
        $this->ending('a', '2026-03-02T09:58:59.999Z', '3.00');
        $this->ending('b', '2026-12-31T23:57:30Z', '3.00');

        $windows = Forecast::query()->where('rule_code', 'A_PURPLE')->orderBy('window_starts_at')->pluck('window_starts_at')->map->toIso8601ZuluString()->all();

        $this->assertSame(['2026-03-02T10:01:00Z', '2027-01-01T00:00:00Z'], $windows);
    }

    public function test_hit_inside_window_and_boundaries_are_inclusive_exclusive(): void
    {
        $this->heartbeats('2026-03-02T09:32:00Z', '2026-03-02T09:36:20Z');
        $this->ending('t', '2026-03-02T09:32:47Z', '10.50');
        $this->ending('early', '2026-03-02T09:34:59.999Z', '20.00');
        $this->ending('edge-start', '2026-03-02T09:35:00.000Z', '1.50');
        $this->ending('edge-end', '2026-03-02T09:36:00.000Z', '30.00');
        $this->heartbeats('2026-03-02T09:36:05Z', '2026-03-02T09:36:15Z');

        $forecast = Forecast::query()->where('rule_code', 'A_PINK')->where('window_starts_at', '2026-03-02 09:35:00+00')->sole();
        $this->assertSame(ForecastState::Miss, $forecast->state, 'Pink just before and exactly at window end do not count');
    }

    public function test_pink_at_window_start_is_a_hit(): void
    {
        $this->heartbeats('2026-03-02T09:32:00Z', '2026-03-02T09:36:20Z');
        $this->ending('t', '2026-03-02T09:32:47Z', '10.50');
        $this->ending('hit', '2026-03-02T09:35:00.000Z', '11.00');
        $this->heartbeats('2026-03-02T09:36:05Z', '2026-03-02T09:36:15Z');

        $forecast = Forecast::query()->where('rule_code', 'A_PINK')->where('window_starts_at', '2026-03-02 09:35:00+00')->sole();
        $this->assertSame(ForecastState::Hit, $forecast->state);
        $this->assertSame($this->roundModel('hit')->id, $forecast->matched_round_id);
    }

    public function test_forecast_stays_pending_until_window_and_grace_are_observed(): void
    {
        $this->heartbeats('2026-03-02T09:32:00Z', '2026-03-02T09:35:30Z');
        $this->ending('t', '2026-03-02T09:32:47Z', '10.50');

        $this->assertSame(ForecastState::Pending, $this->forecast('A_PINK')->refresh()->state);

        $this->heartbeats('2026-03-02T09:35:35Z', '2026-03-02T09:36:05Z');
        $this->assertSame(ForecastState::Pending, $this->forecast('A_PINK')->refresh()->state, 'Grace period not yet covered');

        $this->heartbeat('2026-03-02T09:36:10Z');
        $this->assertSame(ForecastState::Miss, $this->forecast('A_PINK')->refresh()->state);
    }

    public function test_incomplete_window_is_unscored_never_a_miss(): void
    {
        $this->heartbeats('2026-03-02T09:32:00Z', '2026-03-02T09:35:10Z');
        $this->ending('t', '2026-03-02T09:32:47Z', '10.50');
        // Feed silent from 09:35:10 until 09:37:00 (gap > 15 s), then resumes.
        $this->heartbeats('2026-03-02T09:37:00Z', '2026-03-02T09:37:30Z');

        $forecast = $this->forecast('A_PINK')->refresh();
        $this->assertSame(ForecastState::Unscored, $forecast->state);
        $this->assertSame('coverage_incomplete', $forecast->unscored_reason);
    }

    public function test_forecast_issued_after_its_window_opened_is_unscored(): void
    {
        // Ended 09:32:47 but only arrived at 09:35:20, after the target window opened.
        $this->ending('late', '2026-03-02T09:32:47Z', '10.50', receivedAt: '2026-03-02T09:35:20Z');

        $forecast = $this->forecast('A_PINK');
        $this->assertSame(ForecastState::Unscored, $forecast->state);
        $this->assertSame('issued_after_window_opened', $forecast->unscored_reason);
    }

    public function test_late_arriving_round_inside_window_before_scoring_counts(): void
    {
        $this->heartbeats('2026-03-02T09:32:00Z', '2026-03-02T09:36:00Z');
        $this->ending('t', '2026-03-02T09:32:47Z', '10.50');
        $this->ending('late-pink', '2026-03-02T09:35:58Z', '12.00', receivedAt: '2026-03-02T09:36:03Z');
        $this->heartbeats('2026-03-02T09:36:05Z', '2026-03-02T09:36:15Z');

        $this->assertSame(ForecastState::Hit, $this->forecast('A_PINK')->refresh()->state);
    }

    public function test_late_round_after_scoring_revises_the_forecast_and_is_counted(): void
    {
        $this->heartbeats('2026-03-02T09:32:00Z', '2026-03-02T09:36:20Z');
        $this->ending('t', '2026-03-02T09:32:47Z', '10.50');
        $this->assertSame(ForecastState::Miss, $this->forecast('A_PINK')->refresh()->state);

        $this->ending('very-late', '2026-03-02T09:35:30Z', '15.00', receivedAt: '2026-03-02T09:36:25Z');

        $forecast = $this->forecast('A_PINK')->refresh();
        $this->assertSame(ForecastState::Hit, $forecast->state);
        $this->assertSame(1, $forecast->revision_count);
    }

    public function test_rule_b_triggers_only_on_exactly_11_00(): void
    {
        $this->ending('a', '2026-03-02T09:30:01Z', '10.99');
        $this->ending('b', '2026-03-02T09:30:11Z', '11.01');
        $this->assertSame(0, Forecast::query()->where('rule_code', 'B_11X')->count());

        $this->ending('c', '2026-03-02T09:30:21Z', '11.00');
        $forecast = $this->forecast('B_11X');
        $this->assertSame('2026-03-02T09:33:00Z', $forecast->window_starts_at->toIso8601ZuluString());
        $this->assertSame(['type' => 'at_least', 'value' => '20.00'], $forecast->target);
    }

    public function test_rule_b_scores_20x_or_higher_independently_from_rule_a(): void
    {
        $this->heartbeats('2026-03-02T09:30:00Z', '2026-03-02T09:34:15Z');
        $this->ending('c', '2026-03-02T09:30:21Z', '11.00');
        $this->ending('hit', '2026-03-02T09:33:30Z', '20.00');
        $this->heartbeats('2026-03-02T09:34:05Z', '2026-03-02T09:34:15Z');

        $this->assertSame(ForecastState::Hit, $this->forecast('B_11X')->refresh()->state);
        $this->assertSame(ForecastState::Hit, Forecast::query()->where('rule_code', 'A_PINK')->where('window_starts_at', '2026-03-02 09:33:00+00')->sole()->state);
    }

    public function test_end_without_provider_timestamp_is_stored_but_issues_no_minute_forecast(): void
    {
        $this->heartbeat('2026-03-02T09:30:00Z');
        $this->send(FeedEventType::RoundEnded, 'no-ts', null, '15.00', receivedAt: '2026-03-02T09:30:02Z');

        $round = $this->roundModel('no-ts');
        $this->assertNull($round->provider_ended_at);
        $this->assertSame('pink', $round->colour->value);
        $this->assertSame(0, Forecast::query()->count());
    }

    public function test_start_events_require_a_provider_timestamp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new NormalizedFeedEvent(FeedEventType::RoundStarted, 'demo', 'r', DataSource::Replay, 'x');
    }
}
