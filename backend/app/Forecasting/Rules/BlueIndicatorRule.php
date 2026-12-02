<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;

/**
 * Rule C: specific displayed blue values as indicators of a 50x+ result within the next N rounds.
 * Each indicator value is reported as its own variant.
 */
class BlueIndicatorRule extends ForecastRule
{
    public function code(): string
    {
        return 'C_BLUE_INDICATORS';
    }

    public function title(): string
    {
        return 'Rule C — Blue indicator values before a large pink';
    }

    public function triggerDescription(array $params): string
    {
        return 'A round closes at exactly one of: '.implode(', ', array_map(fn ($v) => "{$v}x", $params['trigger_multipliers'])).'.';
    }

    public function targetDescription(array $params): string
    {
        return "At least one round of {$params['target_min_multiplier']}x or higher.";
    }

    public function windowDescription(array $params): string
    {
        return "The next {$params['horizon_rounds']} completed rounds after the trigger (the trigger round is excluded). A feed gap makes the forecast unscored.";
    }

    public function assumptions(array $params): array
    {
        return ["N = {$params['horizon_rounds']} rounds is an experimental default; the notes do not define N. Changing N creates a new rule version."];
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => (int) $params['horizon_rounds'], 'target' => ['type' => 'at_least', 'value' => $params['target_min_multiplier']]];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;
        $value = Multiplier::normalize((string) $round->final_multiplier);

        if (! Multiplier::in($value, $params['trigger_multipliers'])) {
            return [];
        }

        return [$this->nextRounds(
            key: "round:{$round->id}",
            anchor: $round,
            horizon: (int) $params['horizon_rounds'],
            target: ['type' => 'at_least', 'value' => $params['target_min_multiplier']],
            variant: "indicator {$value}x",
            features: ['indicator' => $value],
        )];
    }
}
