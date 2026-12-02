<?php

namespace App\Forecasting\Rules;

use App\Forecasting\ForecastDraft;
use App\Forecasting\RoundHistory;
use App\Forecasting\TargetMatcher;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

abstract class ForecastRule
{
    abstract public function code(): string;

    abstract public function title(): string;

    /**
     * @param  array<string, mixed>  $params
     */
    abstract public function triggerDescription(array $params): string;

    /**
     * @param  array<string, mixed>  $params
     */
    abstract public function targetDescription(array $params): string;

    /**
     * @param  array<string, mixed>  $params
     */
    abstract public function windowDescription(array $params): string;

    /**
     * How the matched baseline is computed: same target, same horizon, ordinary windows.
     *
     * @param  array<string, mixed>  $params
     * @return array{kind: string, minutes?: int, horizon?: int, target: array<string, mixed>, condition?: array<string, mixed>|null}
     */
    abstract public function baseline(array $params): array;

    /**
     * Explicit assumptions and experimental choices not defined by the source notes.
     *
     * @param  array<string, mixed>  $params
     * @return array<int, string>
     */
    public function assumptions(array $params): array
    {
        return [];
    }

    /**
     * Whether the rule depends on real round end times (clock minutes, hours). Such rules are not
     * applicable to order-only imported history.
     */
    public function usesClockTime(): bool
    {
        return false;
    }

    /**
     * A disabled-reason when the rule cannot run with these params (e.g. undefined thresholds).
     *
     * @param  array<string, mixed>  $params
     */
    public function missingDefinition(array $params): ?string
    {
        return null;
    }

    /**
     * @return array<int, ForecastDraft>
     */
    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        return [];
    }

    /**
     * Scheduled rules issue forecasts from the clock rather than from a round.
     *
     * @return array<int, ForecastDraft>
     */
    public function onClock(Stream $stream, RuleVersion $version, CarbonImmutable $now): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(RuleVersion $version): array
    {
        $params = $version->params;

        return [
            'code' => $this->code(),
            'title' => $this->title(),
            'version' => $version->version,
            'rule_version_id' => $version->id,
            'enabled' => $version->enabled && $this->missingDefinition($params) === null,
            'disabled_reason' => ! $version->enabled ? ($this->missingDefinition($params) ?? 'Disabled by researcher.') : $this->missingDefinition($params),
            'params' => $params,
            'trigger' => $this->triggerDescription($params),
            'target' => $this->targetDescription($params),
            'window' => $this->windowDescription($params),
            'assumptions' => $this->assumptions($params),
            'effective_from' => $version->effective_from?->toIso8601ZuluString('millisecond'),
            'effective_until' => $version->effective_until?->toIso8601ZuluString('millisecond'),
        ];
    }

    /**
     * Length of the run satisfying $predicate that ends at $tail[$index], or null if the run reaches
     * the start of the contiguous tail (its true length is unknown because of a feed gap).
     *
     * @param  Collection<int, Round>  $tail
     */
    protected static function runEndingAt(Collection $tail, int $index, callable $predicate): ?int
    {
        $length = 0;

        for ($i = $index; $i >= 0; $i--) {
            if (! $predicate($tail[$i])) {
                return $length;
            }

            $length++;
        }

        return null;
    }

    protected static function isColour(string $colour): \Closure
    {
        return fn (Round $round): bool => $round->colour?->value === $colour;
    }

    protected function nextRounds(string $key, Round $anchor, int $horizon, array $target, ?string $variant = null, array $features = []): ForecastDraft
    {
        return new ForecastDraft(
            key: $key,
            kind: Forecast::KIND_NEXT_ROUNDS,
            target: $target,
            targetDescription: TargetMatcher::describe($target).' in the next '.($horizon === 1 ? 'round' : "{$horizon} completed rounds"),
            anchorRound: $anchor,
            horizonRounds: $horizon,
            triggerRound: $anchor,
            variant: $variant,
            features: $features,
        );
    }
}
