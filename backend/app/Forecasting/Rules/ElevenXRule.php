<?php

namespace App\Forecasting\Rules;

use App\Forecasting\ForecastDraft;
use App\Forecasting\RoundHistory;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;

/**
 * Rule B: a round closing at exactly 11.00x forecasts a 20.00x-or-higher result three minutes later.
 */
class ElevenXRule extends ForecastRule
{
    public function code(): string
    {
        return 'B_11X';
    }

    public function usesClockTime(): bool
    {
        return true;
    }

    public function title(): string
    {
        return 'Rule B — Exactly 11.00x, then 20x+ three minutes later';
    }

    public function triggerDescription(array $params): string
    {
        return "A round closes at exactly {$params['trigger_multiplier']}x (decimal comparison).";
    }

    public function targetDescription(array $params): string
    {
        return "At least one round of {$params['target_min_multiplier']}x or higher ends in the target minute.";
    }

    public function windowDescription(array $params): string
    {
        return "The clock minute {$params['minute_offset']} minutes after the trigger's minute.";
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'clock_window', 'minutes' => 1, 'target' => ['type' => 'at_least', 'value' => $params['target_min_multiplier']]];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;

        if ($round->provider_ended_at === null || ! Multiplier::equals((string) $round->final_multiplier, $params['trigger_multiplier'])) {
            return [];
        }

        $start = $round->provider_ended_at->startOfMinute()->addMinutes((int) $params['minute_offset']);

        return [new ForecastDraft(
            key: 'minute@'.$start->toIso8601ZuluString(),
            kind: Forecast::KIND_CLOCK_MINUTE,
            target: ['type' => 'at_least', 'value' => $params['target_min_multiplier']],
            targetDescription: "at least one round of {$params['target_min_multiplier']}x or higher ends in this minute",
            windowStartsAt: $start,
            windowEndsAt: $start->addMinute(),
            triggerRound: $round,
        )];
    }
}
