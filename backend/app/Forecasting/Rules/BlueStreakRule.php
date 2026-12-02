<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Round;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;

/**
 * S2: six to eight consecutive blues, then a "big pink". Threshold and horizon are researcher-set
 * before testing; each streak length is a separate variant.
 */
class BlueStreakRule extends ForecastRule
{
    public function code(): string
    {
        return 'S2_BLUE_STREAK';
    }

    public function title(): string
    {
        return 'S2 — Six to eight consecutive blues → big pink';
    }

    public function triggerDescription(array $params): string
    {
        return 'The consecutive blue streak reaches exactly '.implode(', ', $params['streak_lengths']).' rounds (each length scored separately).';
    }

    public function targetDescription(array $params): string
    {
        return "At least one round of {$params['target_min_multiplier']}x or higher.";
    }

    public function windowDescription(array $params): string
    {
        return "The next {$params['horizon_rounds']} completed round(s).";
    }

    public function assumptions(array $params): array
    {
        return ["\"Big pink\" = {$params['target_min_multiplier']}x or higher and horizon = {$params['horizon_rounds']} round(s) are experimental interpretations; the source defines neither."];
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => (int) $params['horizon_rounds'], 'target' => ['type' => 'at_least', 'value' => $params['target_min_multiplier']]];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;
        $length = $history->runLengthAtEnd(self::isColour('blue'));

        if ($length === null || ! in_array($length, array_map('intval', $params['streak_lengths']), true)) {
            return [];
        }

        return [$this->nextRounds(
            "round:{$round->id}:len{$length}",
            $round,
            (int) $params['horizon_rounds'],
            ['type' => 'at_least', 'value' => $params['target_min_multiplier']],
            "streak {$length}",
            ['streak_length' => $length],
        )];
    }
}
