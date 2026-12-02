<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Round;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;

/**
 * S3: when a purple streak first reaches five, forecast the next round strictly above 20.00x.
 */
class FivePurplesRule extends ForecastRule
{
    public function code(): string
    {
        return 'S3_FIVE_PURPLES';
    }

    public function title(): string
    {
        return 'S3 — Five consecutive purples → above 20x next';
    }

    public function triggerDescription(array $params): string
    {
        return "A purple streak first reaches exactly {$params['streak_length']} consecutive rounds.";
    }

    public function targetDescription(array $params): string
    {
        return "The next round ends strictly above {$params['target_above_multiplier']}x (exactly {$params['target_above_multiplier']}x is a miss).";
    }

    public function windowDescription(array $params): string
    {
        return 'The next completed round only.';
    }

    public function assumptions(array $params): array
    {
        return ['Next-round horizon is an implementation assumption.'];
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => (int) $params['horizon_rounds'], 'target' => ['type' => 'above', 'value' => $params['target_above_multiplier']]];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;

        if ($history->runLengthAtEnd(self::isColour('purple')) !== (int) $params['streak_length']) {
            return [];
        }

        return [$this->nextRounds("round:{$round->id}", $round, (int) $params['horizon_rounds'], ['type' => 'above', 'value' => $params['target_above_multiplier']])];
    }
}
