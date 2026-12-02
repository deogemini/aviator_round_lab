<?php

namespace App\Forecasting;

use App\Models\LabSetting;
use App\Models\NextRoundEstimate;
use App\Models\Round;
use App\Models\Stream;
use App\Support\Stats;
use Carbon\CarbonImmutable;

/**
 * Saves the next-round estimates (flight duration and range probabilities) immediately after a
 * round closes, binds them to the next round only when the binding and issue time can be verified,
 * and scores them when that round closes. Duration is never derived from a multiplier or colour.
 */
class NextRoundEstimator
{
    public function __construct(private CoverageService $coverage) {}

    public function onRoundClosed(Stream $stream, Round $round, CarbonImmutable $issuedAt): void
    {
        if ($stream->order_only) {
            $this->bindBySequence($stream, $round);
        }

        $this->scoreBoundTo($round);
        $this->expireUnbound($stream, $round);

        if ($round->provider_ended_at !== null) {
            $this->issueAfter($stream, $round, $issuedAt);
        }
    }

    public function onRoundStarted(Stream $stream, Round $round): void
    {
        if ($round->provider_started_at === null || $round->received_started_at === null) {
            return;
        }

        $estimate = NextRoundEstimate::query()
            ->where('stream_id', $stream->id)
            ->where('state', NextRoundEstimate::STATE_PENDING)
            ->whereNull('target_round_id')
            ->latest('id')
            ->first();

        if ($estimate === null) {
            return;
        }

        $after = $estimate->afterRound;

        if ($after->provider_ended_at > $round->provider_started_at) {
            return;
        }

        $reason = $this->bindingProblem($stream, $estimate, $after, $round);

        $estimate->update($reason === null
            ? ['target_round_id' => $round->id]
            : ['target_round_id' => $round->id, 'state' => NextRoundEstimate::STATE_UNSCORED, 'unscored_reason' => $reason]);
    }

    private function bindingProblem(Stream $stream, NextRoundEstimate $estimate, Round $after, Round $round): ?string
    {
        $knownAt = $round->received_ended_at !== null ? $round->received_started_at->min($round->received_ended_at) : $round->received_started_at;

        if ($estimate->issued_at > $knownAt) {
            return 'issue_time_not_before_round_start';
        }

        $between = Round::query()
            ->where('stream_id', $stream->id)
            ->where('id', '!=', $round->id)
            ->where('provider_ended_at', '>', $after->provider_ended_at)
            ->where('provider_ended_at', '<=', $round->provider_started_at)
            ->exists();

        if ($between) {
            return 'another_round_between';
        }

        if ($after->provider_sequence !== null && $round->provider_sequence !== null && $round->provider_sequence !== $after->provider_sequence + 1) {
            return 'sequence_gap';
        }

        if (! $this->coverage->covers($stream->id, $after->provider_ended_at, $round->provider_started_at)) {
            return 'coverage_gap_before_start';
        }

        return null;
    }

    /**
     * Order-only history has no start events: the estimate saved after round N binds to round N+1
     * only when the provider sequence is exactly consecutive (an import gap breaks the binding).
     */
    private function bindBySequence(Stream $stream, Round $round): void
    {
        if ($round->provider_sequence === null) {
            return;
        }

        NextRoundEstimate::query()
            ->where('stream_id', $stream->id)
            ->where('state', NextRoundEstimate::STATE_PENDING)
            ->whereNull('target_round_id')
            ->whereHas('afterRound', fn ($q) => $q->where('provider_sequence', $round->provider_sequence - 1))
            ->update(['target_round_id' => $round->id]);
    }

    private function scoreBoundTo(Round $round): void
    {
        $estimate = NextRoundEstimate::query()
            ->where('target_round_id', $round->id)
            ->where('state', NextRoundEstimate::STATE_PENDING)
            ->first();

        $estimate?->update([
            'state' => NextRoundEstimate::STATE_SCORED,
            'actual_ms' => $round->duration_ms,
            'actual_category' => RangeModel::category((string) $round->final_multiplier),
        ]);
    }

    /**
     * Estimates that were never bound before a later round closed cannot be verified.
     */
    private function expireUnbound(Stream $stream, Round $round): void
    {
        if ($round->provider_ended_at === null) {
            return;
        }

        NextRoundEstimate::query()
            ->where('stream_id', $stream->id)
            ->where('state', NextRoundEstimate::STATE_PENDING)
            ->whereNull('target_round_id')
            ->where('after_round_id', '!=', $round->id)
            ->whereHas('afterRound', fn ($q) => $q->where('provider_ended_at', '<', $round->provider_ended_at))
            ->update(['state' => NextRoundEstimate::STATE_UNSCORED, 'unscored_reason' => 'next_round_start_not_observed']);
    }

    private function issueAfter(Stream $stream, Round $round, CarbonImmutable $issuedAt): void
    {
        $lookback = LabSetting::lookbackRounds();
        $history = RoundHistory::upTo($round, $issuedAt, $lookback);
        $rounds = $history->rounds();

        $durations = $rounds->whereNotNull('duration_ms')->pluck('duration_ms')->all();
        $historical = count($durations) >= (int) config('lab.minimum_duration_sample');

        $featureDurations = [];
        $previous = null;

        foreach ($rounds as $r) {
            if ($previous !== null && $previous->colour === $round->colour && $r->duration_ms !== null) {
                $featureDurations[] = $r->duration_ms;
            }

            $previous = $r;
        }

        $feature = count($featureDurations) >= (int) config('lab.minimum_duration_sample');
        $baseline = RangeModel::baseline($rounds);
        $model = RangeModel::featureModel($rounds, $history->contiguityFlags());

        NextRoundEstimate::query()->firstOrCreate(
            ['stream_id' => $stream->id, 'after_round_id' => $round->id],
            [
                'mode' => $stream->source->value,
                'issued_at' => $issuedAt,
                'lookback_rounds' => $lookback,
                'historical_n' => count($durations),
                'historical_median_ms' => $historical ? (int) round(Stats::median($durations)) : null,
                'historical_p25_ms' => $historical ? (int) round(Stats::percentile($durations, 25)) : null,
                'historical_p75_ms' => $historical ? (int) round(Stats::percentile($durations, 75)) : null,
                'feature_key' => 'previous_colour:'.$round->colour->value,
                'feature_n' => count($featureDurations),
                'feature_median_ms' => $feature ? (int) round(Stats::median($featureDurations)) : null,
                'feature_p25_ms' => $feature ? (int) round(Stats::percentile($featureDurations, 25)) : null,
                'feature_p75_ms' => $feature ? (int) round(Stats::percentile($featureDurations, 75)) : null,
                'range_baseline' => $baseline['probabilities'],
                'range_baseline_n' => $baseline['n'],
                'range_feature' => $model['probabilities'],
                'range_feature_n' => $model['n'],
                'range_feature_context' => $model['context'],
                'state' => NextRoundEstimate::STATE_PENDING,
            ],
        );
    }
}
