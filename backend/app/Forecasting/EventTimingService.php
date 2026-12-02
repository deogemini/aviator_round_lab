<?php

namespace App\Forecasting;

use App\Models\EventTimeForecast;
use App\Models\Round;
use App\Models\Stream;
use App\Support\Stats;
use Carbon\CarbonImmutable;

/**
 * "Estimated time of next event above 7x".
 * On each qualifying event (final multiplier strictly above the threshold) that follows another
 * with no feed gap between them, save predicted_time = second + (second − first). Score it against
 * the first subsequent qualifying event, even if a later one lands closer. The baseline adds the
 * median of previously observed gap-free qualifying intervals to the second timestamp.
 * All arithmetic uses full UTC timestamps, so midnight needs no special handling.
 */
class EventTimingService
{
    public const THRESHOLD = '7.00';

    public const MIN_BASELINE_INTERVALS = 3;

    public const BASELINE_LOOKBACK = 50;

    public function __construct(private CoverageService $coverage) {}

    public static function qualifies(Round $round): bool
    {
        return $round->final_multiplier !== null
            && bccomp((string) $round->final_multiplier, self::THRESHOLD, 2) > 0;
    }

    public function onRoundClosed(Stream $stream, Round $round, CarbonImmutable $issuedAt): void
    {
        if ($stream->order_only || $round->provider_ended_at === null || ! self::qualifies($round)) {
            return;
        }

        $this->scorePending($stream);

        $previous = Round::query()
            ->where('stream_id', $stream->id)
            ->closedInOrder()
            ->where('final_multiplier', '>', self::THRESHOLD)
            ->where('provider_ended_at', '<', $round->provider_ended_at)
            ->where('received_ended_at', '<=', $issuedAt)
            ->reorder()
            ->orderByDesc('provider_ended_at')
            ->first();

        if ($previous === null || ! $this->coverage->covers($stream->id, $previous->provider_ended_at, $round->provider_ended_at)) {
            return;
        }

        $intervalMs = (int) $previous->provider_ended_at->diffInMilliseconds($round->provider_ended_at, true);
        $baselineIntervals = $this->previousIntervals($stream, $round, $issuedAt);
        $baselineMedian = count($baselineIntervals) >= self::MIN_BASELINE_INTERVALS ? (int) round(Stats::median($baselineIntervals)) : null;

        EventTimeForecast::query()->firstOrCreate(
            ['stream_id' => $stream->id, 'experiment_code' => EventTimeForecast::EXPERIMENT_ABOVE_7X, 'second_round_id' => $round->id],
            [
                'mode' => $stream->source->value,
                'threshold_multiplier' => self::THRESHOLD,
                'first_round_id' => $previous->id,
                'first_at' => $previous->provider_ended_at,
                'second_at' => $round->provider_ended_at,
                'issued_at' => $issuedAt,
                'predicted_at' => $round->provider_ended_at->addMilliseconds($intervalMs),
                'baseline_predicted_at' => $baselineMedian !== null ? $round->provider_ended_at->addMilliseconds($baselineMedian) : null,
                'baseline_interval_n' => count($baselineIntervals),
                'state' => 'pending',
            ],
        );

        $this->scorePending($stream);
    }

    public function scorePending(Stream $stream): void
    {
        EventTimeForecast::query()
            ->where('stream_id', $stream->id)
            ->where('state', 'pending')
            ->each(function (EventTimeForecast $forecast) use ($stream) {
                $next = Round::query()
                    ->where('stream_id', $stream->id)
                    ->closedInOrder()
                    ->where('final_multiplier', '>', self::THRESHOLD)
                    ->where('provider_ended_at', '>', $forecast->second_at)
                    ->first();

                if ($next === null) {
                    if ($this->coverageBrokenAfter($stream, $forecast->second_at)) {
                        $forecast->update(['state' => 'unscored', 'unscored_reason' => 'feed_gap_before_next_event']);
                    }

                    return;
                }

                if (! $this->coverage->covers($stream->id, $forecast->second_at, $next->provider_ended_at)) {
                    $forecast->update(['state' => 'unscored', 'unscored_reason' => 'feed_gap_before_next_event', 'actual_round_id' => $next->id, 'actual_at' => $next->provider_ended_at]);

                    return;
                }

                $forecast->update([
                    'state' => 'scored',
                    'actual_round_id' => $next->id,
                    'actual_at' => $next->provider_ended_at,
                    'error_ms' => (int) $forecast->predicted_at->diffInMilliseconds($next->provider_ended_at, true),
                    'baseline_error_ms' => $forecast->baseline_predicted_at !== null
                        ? (int) $forecast->baseline_predicted_at->diffInMilliseconds($next->provider_ended_at, true)
                        : null,
                ]);
            });
    }

    /**
     * Gap-free intervals between consecutive qualifying events observed up to and including $round.
     *
     * @return array<int, int>
     */
    private function previousIntervals(Stream $stream, Round $round, CarbonImmutable $issuedAt): array
    {
        $events = Round::query()
            ->where('stream_id', $stream->id)
            ->closedInOrder()
            ->where('final_multiplier', '>', self::THRESHOLD)
            ->where('provider_ended_at', '<=', $round->provider_ended_at)
            ->where('received_ended_at', '<=', $issuedAt)
            ->reorder()
            ->orderByDesc('provider_ended_at')
            ->limit(self::BASELINE_LOOKBACK + 1)
            ->get()
            ->reverse()
            ->values();

        if ($events->count() < 2) {
            return [];
        }

        $intervals = $this->coverage->intervals($stream->id, $events->first()->provider_ended_at, $round->provider_ended_at);
        $result = [];

        for ($i = 1; $i < $events->count(); $i++) {
            if (CoverageService::coveredBy($intervals, $events[$i - 1]->provider_ended_at, $events[$i]->provider_ended_at)) {
                $result[] = (int) $events[$i - 1]->provider_ended_at->diffInMilliseconds($events[$i]->provider_ended_at, true);
            }
        }

        return $result;
    }

    private function coverageBrokenAfter(Stream $stream, CarbonImmutable $moment): bool
    {
        $intervals = $this->coverage->intervals($stream->id, $moment);

        return $intervals->count() > 1 || ($intervals->first() && $intervals->first()->starts_at > $moment);
    }
}
