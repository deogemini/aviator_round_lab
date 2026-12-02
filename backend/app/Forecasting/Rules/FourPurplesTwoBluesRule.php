<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Round;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;

/**
 * S5: anchor on the fourth consecutive purple. If the next two rounds are blue, forecast purple on
 * the third (primary). If the third is not purple, the fallback forecasts strictly above 4.00x on
 * the fourth. Primary and fallback are separate rules sharing the anchor round in their features.
 */
class FourPurplesTwoBluesRule extends ForecastRule
{
    public function __construct(private bool $fallback) {}

    public function code(): string
    {
        return $this->fallback ? 'S5_FALLBACK_ABOVE_4X' : 'S5_PURPLE_AFTER_TWO_BLUES';
    }

    public function title(): string
    {
        return $this->fallback
            ? 'S5 fallback — third round missed, above 4x on the fourth'
            : 'S5 — Four purples, two blues → purple on the third';
    }

    public function triggerDescription(array $params): string
    {
        $base = "Anchor: the {$params['anchor_purple_count']}th consecutive purple. The first two rounds after the anchor are blue";

        return $this->fallback ? "{$base}, and the third is not purple." : "{$base}.";
    }

    public function targetDescription(array $params): string
    {
        return $this->fallback
            ? "The fourth round after the anchor ends strictly above {$params['target_above_multiplier']}x."
            : 'The third round after the anchor is purple (2.00x–9.99x).';
    }

    public function windowDescription(array $params): string
    {
        return $this->fallback ? 'Exactly the fourth round after the anchor.' : 'Exactly the third round after the anchor.';
    }

    public function baseline(array $params): array
    {
        return $this->fallback
            ? ['kind' => 'rounds', 'horizon' => 1, 'target' => ['type' => 'above', 'value' => $params['target_above_multiplier']]]
            : ['kind' => 'rounds', 'horizon' => 1, 'target' => ['type' => 'colour', 'colour' => 'purple']];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;
        $tail = $history->contiguousTail()->values();
        $needed = $this->fallback ? 4 : 3;

        if ($tail->count() < $needed + 1) {
            return [];
        }

        $anchorIndex = $tail->count() - $needed;
        $anchor = $tail[$anchorIndex];

        if (self::runEndingAt($tail, $anchorIndex, self::isColour('purple')) !== (int) $params['anchor_purple_count']) {
            return [];
        }

        if (! self::isColour('blue')($tail[$anchorIndex + 1]) || ! self::isColour('blue')($tail[$anchorIndex + 2])) {
            return [];
        }

        if ($this->fallback) {
            if (self::isColour('purple')($tail[$anchorIndex + 3])) {
                return [];
            }

            return [$this->nextRounds("anchor:{$anchor->id}", $round, 1, ['type' => 'above', 'value' => $params['target_above_multiplier']], null, ['anchor_round_id' => $anchor->id])];
        }

        return [$this->nextRounds("anchor:{$anchor->id}", $round, 1, ['type' => 'colour', 'colour' => 'purple'], null, ['anchor_round_id' => $anchor->id])];
    }
}
