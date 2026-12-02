<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;

/**
 * S7: "lots of 1x". Counts exact 1.00x results only (separate from blue-range streaks). Cannot run
 * until a researcher sets the count threshold, lookback, target and horizon in a new rule version.
 */
class OneXStreakRule extends ForecastRule
{
    public function code(): string
    {
        return 'S7_ONE_X_STREAK';
    }

    public function title(): string
    {
        return 'S7 — Many exact 1.00x results';
    }

    public function triggerDescription(array $params): string
    {
        return sprintf('At least %s results of exactly 1.00x within the last %s consecutive rounds.', $params['min_one_x_count'] ?? '?', $params['lookback_rounds'] ?? '?');
    }

    public function targetDescription(array $params): string
    {
        return sprintf('At least one round of %sx or higher.', $params['target_min_multiplier'] ?? '?');
    }

    public function windowDescription(array $params): string
    {
        return sprintf('The next %s completed rounds.', $params['horizon_rounds'] ?? '?');
    }

    public function missingDefinition(array $params): ?string
    {
        foreach (['min_one_x_count', 'lookback_rounds', 'target_min_multiplier', 'horizon_rounds'] as $key) {
            if (blank($params[$key] ?? null)) {
                return 'Disabled until the 1.00x count threshold, lookback, target and horizon are set.';
            }
        }

        return null;
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => (int) ($params['horizon_rounds'] ?? 1), 'target' => ['type' => 'at_least', 'value' => $params['target_min_multiplier'] ?? '10.00']];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;

        if ($this->missingDefinition($params) !== null) {
            return [];
        }

        $tail = $history->contiguousTail();
        $lookback = (int) $params['lookback_rounds'];

        if ($tail->count() < $lookback) {
            return [];
        }

        $ones = $tail->slice(-$lookback)->filter(fn (Round $r) => Multiplier::equals((string) $r->final_multiplier, '1.00'))->count();

        if ($ones < (int) $params['min_one_x_count']) {
            return [];
        }

        return [$this->nextRounds("round:{$round->id}", $round, (int) $params['horizon_rounds'], ['type' => 'at_least', 'value' => $params['target_min_multiplier']], null, ['one_x_count' => $ones])];
    }
}
