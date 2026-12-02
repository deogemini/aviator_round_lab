<?php

namespace Tests\Feature;

use App\Enums\ForecastState;
use App\Forecasting\PerformanceReport;
use App\Forecasting\RuleRegistry;
use App\Models\Forecast;
use Tests\LabTestCase;

class NextRoundRulesTest extends LabTestCase
{
    private function forecasts(string $rule)
    {
        return Forecast::query()->where('rule_code', $rule)->orderBy('id')->get();
    }

    public function test_rule_c_uses_the_next_n_rounds_and_excludes_the_trigger(): void
    {
        $this->bootRules(['C_BLUE_INDICATORS']);
        $rounds = $this->sequenceOfRounds('c', '2026-03-04T10:00:00Z', ['1.43', '1.80', '2.10', '1.05', '3.00', '50.00', '60.00']);

        $forecast = $this->forecasts('C_BLUE_INDICATORS')->sole();
        $this->assertSame(5, $forecast->horizon_rounds);
        $this->assertSame('indicator 1.43x', $forecast->variant);
        $this->assertSame(ForecastState::Hit, $forecast->state);
        $this->assertSame($rounds[5]->id, $forecast->matched_round_id, '50.00x on the fifth round counts');
        $this->assertSame($rounds[1]->provider_ended_at->toIso8601ZuluString('millisecond'), $forecast->window_starts_at->toIso8601ZuluString('millisecond'));
        $this->assertSame($rounds[5]->provider_ended_at->toIso8601ZuluString('millisecond'), $forecast->window_ends_at->toIso8601ZuluString('millisecond'));
    }

    public function test_rule_c_match_on_the_sixth_round_is_a_miss(): void
    {
        $this->bootRules(['C_BLUE_INDICATORS']);
        $this->sequenceOfRounds('c', '2026-03-04T10:00:00Z', ['1.13', '1.80', '2.10', '3.05', '3.00', '49.99', '75.00']);

        $this->assertSame(ForecastState::Miss, $this->forecasts('C_BLUE_INDICATORS')->sole()->state);
    }

    public function test_rule_c_triggers_only_on_listed_exact_values(): void
    {
        $this->bootRules(['C_BLUE_INDICATORS']);
        $this->sequenceOfRounds('c', '2026-03-04T10:00:00Z', ['1.14', '1.44', '1.00', '1.42', '1.10']);

        $this->assertSame(['indicator 1.00x', 'indicator 1.42x'], $this->forecasts('C_BLUE_INDICATORS')->pluck('variant')->all());
    }

    public function test_rule_c_horizon_with_a_feed_gap_is_unscored(): void
    {
        $this->bootRules(['C_BLUE_INDICATORS']);
        $this->sequenceOfRounds('c', '2026-03-04T10:00:00Z', ['1.29', '1.50', '1.60']);
        $this->sequenceOfRounds('d', '2026-03-04T10:02:00Z', ['1.70', '2.00', '3.00']);

        $forecast = $this->forecasts('C_BLUE_INDICATORS')->first();
        $this->assertSame(ForecastState::Unscored, $forecast->state);
        $this->assertStringContainsString('coverage_gap', $forecast->unscored_reason);
    }

    public function test_rule_version_change_applies_only_to_later_forecasts(): void
    {
        $this->bootRules(['C_BLUE_INDICATORS']);
        $this->sequenceOfRounds('a', '2026-03-04T10:00:00Z', ['1.49', '1.50', '1.60']);

        $registry = app(RuleRegistry::class);
        $current = $registry->current('C_BLUE_INDICATORS');
        $registry->createVersion('C_BLUE_INDICATORS', ['horizon_rounds' => 2] + $current->params, true, 'test', $this->at('2026-03-04T10:00:25Z'));

        $this->sequenceOfRounds('b', '2026-03-04T10:00:30Z', ['1.49', '1.50', '1.60', '1.70', '1.80', '1.90', '1.91']);

        $forecasts = $this->forecasts('C_BLUE_INDICATORS');
        $this->assertSame([5, 2], $forecasts->pluck('horizon_rounds')->all());
        $this->assertSame([1, 2], $forecasts->map(fn ($f) => $f->ruleVersion->version)->all());
        $this->assertSame([ForecastState::Miss, ForecastState::Miss], $forecasts->pluck('state')->all());
    }

    public function test_enabling_an_undefined_rule_is_refused(): void
    {
        $this->bootRules();
        $this->expectException(\InvalidArgumentException::class);

        app(RuleRegistry::class)->createVersion('S7_ONE_X_STREAK', config('lab.rules.S7_ONE_X_STREAK.params'), true);
    }

    public function test_s2_blue_streak_lengths_are_separate_variants(): void
    {
        $this->bootRules(['S2_BLUE_STREAK']);
        $this->sequenceOfRounds('s', '2026-03-04T10:00:00Z', ['3.00', '1.1', '1.2', '1.3', '1.4', '1.5', '1.6', '1.7', '12.00']);

        $forecasts = $this->forecasts('S2_BLUE_STREAK');
        $this->assertSame(['streak 6', 'streak 7'], $forecasts->pluck('variant')->all());
        $this->assertSame([ForecastState::Miss, ForecastState::Hit], $forecasts->pluck('state')->all());
        $this->assertSame(6, $forecasts[0]->features['streak_length']);
    }

    public function test_s2_streak_whose_start_is_unknown_does_not_trigger(): void
    {
        $this->bootRules(['S2_BLUE_STREAK']);
        $this->sequenceOfRounds('s', '2026-03-04T10:00:00Z', ['1.1', '1.2', '1.3', '1.4', '1.5', '1.6']);

        $this->assertCount(0, $this->forecasts('S2_BLUE_STREAK'));
    }

    public function test_s3_fires_once_when_purples_first_reach_five_and_exact_20_is_a_miss(): void
    {
        $this->bootRules(['S3_FIVE_PURPLES']);
        $this->sequenceOfRounds('p', '2026-03-04T10:00:00Z', ['1.50', '2.0', '3.0', '4.0', '5.0', '6.0', '20.00']);

        $forecast = $this->forecasts('S3_FIVE_PURPLES')->sole();
        $this->assertSame(ForecastState::Miss, $forecast->state, '20.00x is not strictly above 20.00x');
    }

    public function test_s3_does_not_fire_across_a_feed_gap(): void
    {
        $this->bootRules(['S3_FIVE_PURPLES']);
        $this->sequenceOfRounds('a', '2026-03-04T10:00:00Z', ['1.50', '2.0', '3.0']);
        $this->sequenceOfRounds('b', '2026-03-04T10:05:00Z', ['4.0', '5.0', '6.0']);

        $this->assertCount(0, $this->forecasts('S3_FIVE_PURPLES'));
    }

    public function test_s5_primary_miss_and_fallback_hit_are_both_recorded(): void
    {
        $this->bootRules(['S5_PURPLE_AFTER_TWO_BLUES', 'S5_FALLBACK_ABOVE_4X']);
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['1.50', '2.0', '3.0', '4.0', '5.0', '1.1', '1.2', '1.3', '4.01']);

        $primary = $this->forecasts('S5_PURPLE_AFTER_TWO_BLUES')->sole();
        $fallback = $this->forecasts('S5_FALLBACK_ABOVE_4X')->sole();

        $this->assertSame(ForecastState::Miss, $primary->state);
        $this->assertSame(ForecastState::Hit, $fallback->state);
        $this->assertSame($primary->features['anchor_round_id'], $fallback->features['anchor_round_id']);

        $report = app(PerformanceReport::class)->build($this->stream());
        $summary = collect($report['rules'])->firstWhere('code', 'S5_FALLBACK_ABOVE_4X')['sequence_summary'];
        $this->assertSame(1, $summary['only_fallback_succeeded']);
    }

    public function test_s5_needs_exactly_the_fourth_consecutive_purple_as_anchor(): void
    {
        $this->bootRules(['S5_PURPLE_AFTER_TWO_BLUES']);
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['1.50', '2.0', '3.0', '4.0', '5.0', '6.0', '1.1', '1.2']);

        $this->assertCount(0, $this->forecasts('S5_PURPLE_AFTER_TWO_BLUES'));
    }

    public function test_s6_counts_three_purples_and_three_blues_in_any_order(): void
    {
        $this->bootRules(['S6_FOUR_PURPLES_RATIO']);
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['1.50', '2.0', '3.0', '4.0', '5.0', '1.1', '2.2', '1.3', '1.4', '2.5', '1.6', '2.7', '2.8']);

        $forecast = $this->forecasts('S6_FOUR_PURPLES_RATIO')->sole();
        $this->assertSame(6, $forecast->horizon_rounds);
        $this->assertSame(ForecastState::Hit, $forecast->state);
    }

    public function test_s1_blue_outcome_triggers_cooldown_but_purple_does_not(): void
    {
        $this->bootRules(['S1_BALANCED_TWO_BLUES']);
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['1.1', '2.0', '1.2', '2.1', '1.3', '2.2', '1.4', '1.5', '1.6']);

        $forecasts = $this->forecasts('S1_BALANCED_TWO_BLUES');
        $this->assertCount(1, $forecasts, 'Second qualifying pattern suppressed by cooldown after the blue miss');
        $this->assertSame(ForecastState::Miss, $forecasts[0]->state);
    }

    public function test_s1_purple_miss_has_no_cooldown(): void
    {
        $this->bootRules(['S1_BALANCED_TWO_BLUES']);
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['1.1', '2.0', '1.2', '2.1', '1.3', '2.2', '1.4', '1.5', '2.3', '1.6', '1.7']);

        $forecasts = $this->forecasts('S1_BALANCED_TWO_BLUES');
        $this->assertCount(2, $forecasts);
        $this->assertSame(ForecastState::Miss, $forecasts[0]->state);
    }

    public function test_disabled_rules_never_issue_forecasts(): void
    {
        $this->bootRules();
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['2.0', '2.1', '1.1', '2.0', '2.1', '1.1', '1.00', '1.00', '1.00']);

        $this->assertSame(0, Forecast::query()->whereIn('rule_code', ['S4_PPB_5X', 'S4_PPB_PINK', 'S7_ONE_X_STREAK'])->count());
    }

    public function test_s7_runs_once_researcher_defines_it(): void
    {
        $this->bootRules(['S7_ONE_X_STREAK']);
        app(RuleRegistry::class)->createVersion('S7_ONE_X_STREAK', ['min_one_x_count' => 3, 'lookback_rounds' => 5, 'target_min_multiplier' => '10.00', 'horizon_rounds' => 2], true, 'defined', $this->at('2026-03-04T09:00:00Z'));
        $this->sequenceOfRounds('x', '2026-03-04T10:00:00Z', ['1.00', '1.50', '1.00', '1.00', '2.00', '15.00', '1.20']);

        $forecast = $this->forecasts('S7_ONE_X_STREAK')->first();
        $this->assertSame(3, $forecast->features['one_x_count']);
        $this->assertSame(ForecastState::Hit, $forecast->state);
    }
}
