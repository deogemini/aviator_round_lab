<?php

namespace App\Forecasting\Rules;

use App\Forecasting\RoundHistory;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * S1: a balanced blue/purple sequence followed by two blues forecasts pink on the next round.
 * A blue outcome suppresses the rule for the following rounds (cooldown); purple does not.
 */
class BalancedTwoBluesRule extends ForecastRule
{
    public function code(): string
    {
        return 'S1_BALANCED_TWO_BLUES';
    }

    public function title(): string
    {
        return 'S1 — Balanced blue/purple, then two blues → pink next';
    }

    public function triggerDescription(array $params): string
    {
        return "The {$params['balance_lookback_rounds']} consecutive rounds before the last two contain exactly {$params['required_blue']} blue and {$params['required_purple']} purple, and the last two rounds are both blue.";
    }

    public function targetDescription(array $params): string
    {
        return 'The next round is pink (10.00x or higher).';
    }

    public function windowDescription(array $params): string
    {
        return "The next completed round only. If it is blue, the rule is suppressed for the following {$params['cooldown_rounds_after_blue']} rounds.";
    }

    public function assumptions(array $params): array
    {
        return ["\"Balanced\" is defined as exactly {$params['required_blue']} blue and {$params['required_purple']} purple in {$params['balance_lookback_rounds']} rounds; the screenshot gives no precise definition."];
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => 1, 'target' => ['type' => 'colour', 'colour' => 'pink']];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;
        $lookback = (int) $params['balance_lookback_rounds'];
        $tail = $history->contiguousTail();

        if ($tail->count() < $lookback + 2) {
            return [];
        }

        $lastTwo = $tail->slice(-2)->values();
        $balanced = $tail->slice(-($lookback + 2), $lookback);

        if (! $lastTwo->every(self::isColour('blue'))) {
            return [];
        }

        $counts = $balanced->countBy(fn (Round $r) => $r->colour->value);

        if (($counts['blue'] ?? 0) !== (int) $params['required_blue'] || ($counts['purple'] ?? 0) !== (int) $params['required_purple']) {
            return [];
        }

        if ($this->inCooldown($round, $tail, $version, (int) $params['cooldown_rounds_after_blue'])) {
            return [];
        }

        return [$this->nextRounds("round:{$round->id}", $round, 1, ['type' => 'colour', 'colour' => 'pink'])];
    }

    /**
     * @param  Collection<int, Round>  $tail
     */
    private function inCooldown(Round $round, $tail, RuleVersion $version, int $cooldown): bool
    {
        $previous = Forecast::query()
            ->where('stream_id', $round->stream_id)
            ->where('rule_version_id', $version->id)
            ->latest('id')
            ->first();

        if ($previous === null) {
            return false;
        }

        $anchorIndex = $tail->search(fn (Round $r) => $r->id === $previous->anchor_round_id);

        if ($anchorIndex === false || ! isset($tail[$anchorIndex + 1])) {
            return false;
        }

        $outcomeIndex = $anchorIndex + 1;

        if ($tail[$outcomeIndex]->colour?->value !== 'blue') {
            return false;
        }

        return ($tail->count() - 1) - $outcomeIndex <= $cooldown;
    }
}
