<?php

namespace App\Forecasting;

use App\Enums\DataSource;
use App\Enums\ForecastState;
use App\Models\CoverageInterval;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Scores forecasts only when their window is fully observed. Missing data is never treated as
 * evidence that no matching round occurred: incomplete coverage gives Unscored, not Miss.
 */
class ForecastScorer
{
    /**
     * Coverage intervals loaded once per scoring pass.
     *
     * @var Collection<int, CoverageInterval>|null
     */
    private ?Collection $intervals = null;

    public function __construct(private CoverageService $coverage) {}

    public function scoreDue(Stream $stream, ?CarbonImmutable $wallNow = null): int
    {
        $scored = 0;
        $pending = Forecast::query()->where('stream_id', $stream->id)->where('state', ForecastState::Pending->value)->exists();

        if (! $pending) {
            return 0;
        }

        $this->intervals = $this->coverage->intervals($stream->id);

        Forecast::query()
            ->where('stream_id', $stream->id)
            ->where('state', ForecastState::Pending->value)
            ->orderBy('id')
            ->each(function (Forecast $forecast) use ($stream, $wallNow, &$scored) {
                $scored += $this->score($forecast, $stream, $wallNow) ? 1 : 0;
            });

        $this->intervals = null;

        return $scored;
    }

    /**
     * Re-check already scored forecasts whose window contains a late-arriving round.
     */
    public function rescoreAffectedBy(Round $round): int
    {
        if ($round->provider_ended_at === null) {
            return 0;
        }

        $stream = $round->stream;
        $revised = 0;
        $this->intervals = $this->coverage->intervals($round->stream_id);

        $affected = Forecast::query()
            ->where('stream_id', $round->stream_id)
            ->whereIn('state', [ForecastState::Hit->value, ForecastState::Miss->value])
            ->where(function ($query) use ($round) {
                $endedAt = $round->provider_ended_at;
                $query->where(fn ($clock) => $clock->where('target_kind', Forecast::KIND_CLOCK_MINUTE)
                    ->where('window_starts_at', '<=', $endedAt)
                    ->where('window_ends_at', '>', $endedAt))
                    ->orWhere(fn ($rounds) => $rounds->where('target_kind', Forecast::KIND_NEXT_ROUNDS)
                        ->where('window_ends_at', '>=', $endedAt)
                        ->whereHas('anchorRound', fn ($anchor) => $anchor->where('provider_ended_at', '<', $endedAt)));
            })
            ->get();

        foreach ($affected as $forecast) {
            $before = [$forecast->state, $forecast->matched_round_id];
            $forecast->state = ForecastState::Pending;

            if (! $this->score($forecast, $stream, null, persist: false)) {
                $forecast->state = $before[0];

                continue;
            }

            if ([$forecast->state, $forecast->matched_round_id] !== $before) {
                $forecast->revision_count++;
                $revised++;
            }

            $forecast->save();
        }

        $this->intervals = null;

        return $revised;
    }

    private function score(Forecast $forecast, Stream $stream, ?CarbonImmutable $wallNow, bool $persist = true): bool
    {
        $result = $forecast->target_kind === Forecast::KIND_CLOCK_MINUTE
            ? $this->scoreClockWindow($forecast, $stream, $wallNow)
            : $this->scoreNextRounds($forecast, $stream, $wallNow);

        if ($result === null) {
            return false;
        }

        $forecast->fill($result + ['scored_at' => CarbonImmutable::now()]);

        if ($persist) {
            $forecast->save();
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null null while still pending
     */
    private function scoreClockWindow(Forecast $forecast, Stream $stream, ?CarbonImmutable $wallNow): ?array
    {
        $grace = (int) config('lab.scoring_grace_seconds');
        $needUntil = $forecast->window_ends_at->addSeconds($grace);

        if (! CoverageService::coveredBy($this->intervals(), $forecast->window_starts_at, $needUntil)) {
            if ($this->dataHasMovedPast($stream, $needUntil) || $this->feedGone($stream, $needUntil, $wallNow)) {
                return $this->unscored('coverage_incomplete');
            }

            return null;
        }

        $rounds = Round::query()
            ->where('stream_id', $stream->id)
            ->closedInOrder()
            ->where('provider_ended_at', '>=', $forecast->window_starts_at)
            ->where('provider_ended_at', '<', $forecast->window_ends_at)
            ->get();

        return $this->outcome($forecast->target, $rounds);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scoreNextRounds(Forecast $forecast, Stream $stream, ?CarbonImmutable $wallNow): ?array
    {
        $anchor = $forecast->anchorRound;
        $horizon = $forecast->horizon_rounds;

        $following = Round::query()
            ->where('stream_id', $stream->id)
            ->closedInOrder()
            ->where('provider_ended_at', '>', $anchor->provider_ended_at)
            ->limit($horizon)
            ->get();

        if ($following->count() < $horizon) {
            if ($this->coverageBrokenAfter($stream, $anchor->provider_ended_at) || $this->feedGone($stream, $anchor->provider_ended_at, $wallNow)) {
                return $this->unscored('coverage_gap_before_horizon_completed');
            }

            return null;
        }

        $last = $following->last();
        $chain = collect([$anchor])->concat($following)->values();
        $intervals = $this->intervals();

        for ($i = 1; $i < $chain->count(); $i++) {
            if (! RoundHistory::contiguous($chain[$i - 1], $chain[$i], $intervals)) {
                return $this->unscored('coverage_gap_in_horizon') + [
                    'window_starts_at' => $following->first()->provider_ended_at,
                    'window_ends_at' => $last->provider_ended_at,
                ];
            }
        }

        return $this->outcome($forecast->target, $following) + [
            'window_starts_at' => $following->first()->provider_ended_at,
            'window_ends_at' => $last->provider_ended_at,
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  Collection<int, Round>  $rounds
     * @return array<string, mixed>
     */
    private function outcome(array $target, Collection $rounds): array
    {
        $result = TargetMatcher::evaluate($target, $rounds);

        return [
            'state' => $result['hit'] ? ForecastState::Hit : ForecastState::Miss,
            'matched_round_id' => $result['matched_index'] !== null ? $rounds[$result['matched_index']]->id : null,
            'unscored_reason' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unscored(string $reason): array
    {
        return ['state' => ForecastState::Unscored, 'unscored_reason' => $reason, 'matched_round_id' => null];
    }

    /**
     * @return Collection<int, CoverageInterval>
     */
    private function intervals(): Collection
    {
        return $this->intervals ?? collect();
    }

    private function dataHasMovedPast(Stream $stream, CarbonImmutable $moment): bool
    {
        $until = $this->intervals()->max(fn ($interval) => $interval->ends_at);

        return $until !== null && $until > $moment;
    }

    private function coverageBrokenAfter(Stream $stream, CarbonImmutable $moment): bool
    {
        $intervals = $this->intervals()->filter(fn ($interval) => $interval->ends_at >= $moment)->values();

        return $intervals->count() > 1 || ($intervals->first() && $intervals->first()->starts_at > $moment);
    }

    /**
     * Demo/live only: the feed has been silent long enough that the window can no longer be verified.
     */
    private function feedGone(Stream $stream, CarbonImmutable $moment, ?CarbonImmutable $wallNow): bool
    {
        if ($wallNow === null || $stream->source === DataSource::Replay) {
            return false;
        }

        $silence = 10 * (int) config('lab.feed_stale_seconds');

        return $wallNow->diffInSeconds($moment, true) > $silence && $wallNow > $moment
            && ($stream->last_received_at === null || $wallNow->diffInSeconds($stream->last_received_at, true) > $silence);
    }
}
