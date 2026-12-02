<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Round;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;

/**
 * S6: four purples, then purple on the second subsequent round; the following six rounds contain
 * exactly three purples and three blues (count-based 1:1 interpretation, order ignored).
 */
class FourPurplesRatioRule extends ForecastRule
{
    public function code(): string
    {
        return 'S6_FOUR_PURPLES_RATIO';
    }

    public function title(): string
    {
        return 'S6 — Four purples, purple two rounds later → 3 purple / 3 blue';
    }

    public function triggerDescription(array $params): string
    {
        return "Anchor: the {$params['anchor_purple_count']}th consecutive purple. The second round after the anchor is purple.";
    }

    public function targetDescription(array $params): string
    {
        return "The next {$params['horizon_rounds']} rounds contain exactly {$params['required_purple']} purple and {$params['required_blue']} blue (any order, no pink).";
    }

    public function windowDescription(array $params): string
    {
        return "The {$params['horizon_rounds']} completed rounds after the second round following the anchor.";
    }

    public function assumptions(array $params): array
    {
        return ['Count-based interpretation of the 1:1 ratio. Alternating order would be a different hypothesis and needs its own rule version.'];
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => (int) $params['horizon_rounds'], 'target' => $this->target($params)];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;
        $tail = $history->contiguousTail()->values();

        if ($tail->count() < 4 || ! self::isColour('purple')($round)) {
            return [];
        }

        $anchorIndex = $tail->count() - 3;

        if (self::runEndingAt($tail, $anchorIndex, self::isColour('purple')) !== (int) $params['anchor_purple_count']) {
            return [];
        }

        return [$this->nextRounds("anchor:{$tail[$anchorIndex]->id}", $round, (int) $params['horizon_rounds'], $this->target($params), null, ['anchor_round_id' => $tail[$anchorIndex]->id])];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function target(array $params): array
    {
        return ['type' => 'colour_counts', 'counts' => ['purple' => (int) $params['required_purple'], 'blue' => (int) $params['required_blue']]];
    }
}
