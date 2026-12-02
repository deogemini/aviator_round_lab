<?php

namespace App\Feeds;

use App\Enums\Colour;
use App\Enums\FeedEventType;
use App\Events\StreamUpdated;
use App\Forecasting\CoverageService;
use App\Forecasting\EventTimingService;
use App\Forecasting\ForecastScorer;
use App\Forecasting\NextRoundEstimator;
use App\Forecasting\RuleEngine;
use App\Models\FeedEvent;
use App\Models\Round;
use App\Models\Stream;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies one stored feed event. Idempotent: an event is processed at most once, rounds are keyed
 * by (stream, external round id) so ids reused in other rooms never collide, and every derived
 * record (forecast, trigger, estimate) is protected by a unique key.
 */
class FeedEventProcessor
{
    public function __construct(
        private CoverageService $coverage,
        private RuleEngine $rules,
        private ForecastScorer $scorer,
        private NextRoundEstimator $estimator,
        private EventTimingService $eventTiming,
    ) {}

    public function process(int $feedEventId): void
    {
        $broadcast = null;

        DB::transaction(function () use ($feedEventId, &$broadcast) {
            $event = FeedEvent::query()->lockForUpdate()->find($feedEventId);

            if ($event === null || $event->processed_at !== null) {
                return;
            }

            $stream = Stream::query()->lockForUpdate()->find($event->stream_id);
            $this->touchStream($stream, $event->received_at, $event->provider_at);

            if ($event->provider_at !== null) {
                $this->coverage->observe($stream, $event->provider_at);
            }

            $type = FeedEventType::from($event->type);
            $rejected = match ($type) {
                FeedEventType::RoundStarted => $this->roundStarted($stream, $event),
                FeedEventType::RoundEnded => $this->roundEnded($stream, $event),
                default => null,
            };

            $this->rules->onClock($stream, $event->received_at);
            $this->scorer->scoreDue($stream, CarbonImmutable::now());
            $this->eventTiming->scorePending($stream);

            $event->update(['processed_at' => CarbonImmutable::now(), 'rejected_reason' => $rejected]);
            $broadcast = ['stream_id' => $stream->id, 'kind' => $type->value];
        });

        if ($broadcast !== null) {
            $this->broadcast($broadcast['stream_id'], $broadcast['kind'], []);
        }
    }

    public function processTick(int $streamId, string $roundId, CarbonImmutable $providerAt, string $multiplier, CarbonImmutable $receivedAt, ?int $sequence): void
    {
        $round = DB::transaction(function () use ($streamId, $roundId, $providerAt, $multiplier, $receivedAt, $sequence) {
            $stream = Stream::query()->lockForUpdate()->find($streamId);
            $this->touchStream($stream, $receivedAt, $providerAt);
            $this->coverage->observe($stream, $providerAt);

            $round = Round::query()->firstOrNew(['stream_id' => $streamId, 'external_round_id' => $roundId]);

            if ($round->exists && ($round->state === Round::STATE_CLOSED || ($round->last_tick_provider_at && $round->last_tick_provider_at >= $providerAt))) {
                return null;
            }

            $round->fill([
                'state' => Round::STATE_FLYING,
                'current_multiplier' => Multiplier::normalize($multiplier),
                'last_tick_provider_at' => $providerAt,
                'provider_sequence' => $round->provider_sequence ?? $sequence,
            ])->save();

            return $round;
        });

        if ($round !== null) {
            $this->broadcast($streamId, 'round_tick', [
                'round_id' => $round->external_round_id,
                'multiplier' => (string) $round->current_multiplier,
                'provider_at' => $providerAt->toIso8601ZuluString('millisecond'),
                'started_at' => $round->provider_started_at?->toIso8601ZuluString('millisecond'),
            ]);
        }
    }

    /**
     * Broadcasting is best-effort: a stopped WebSocket server must never break event processing.
     *
     * @param  array<string, mixed>  $data
     */
    private function broadcast(int $streamId, string $kind, array $data): void
    {
        rescue(fn () => StreamUpdated::dispatch($streamId, $kind, $data), report: false);
    }

    private function touchStream(Stream $stream, CarbonImmutable $receivedAt, ?CarbonImmutable $providerAt): void
    {
        $stream->last_received_at = $stream->last_received_at ? $stream->last_received_at->max($receivedAt) : $receivedAt;

        if ($providerAt !== null) {
            $stream->last_provider_at = $stream->last_provider_at ? $stream->last_provider_at->max($providerAt) : $providerAt;
        }

        $stream->save();
    }

    private function roundStarted(Stream $stream, FeedEvent $event): ?string
    {
        $round = Round::query()->firstOrNew(['stream_id' => $stream->id, 'external_round_id' => $event->external_round_id]);

        if ($round->provider_started_at !== null) {
            return 'duplicate_start';
        }

        $round->fill([
            'state' => $round->state ?? Round::STATE_FLYING,
            'provider_started_at' => $event->provider_at,
            'received_started_at' => $event->received_at,
            'provider_sequence' => $round->provider_sequence ?? ($event->payload['sequence'] ?? null),
        ]);
        $this->applyDuration($round);
        $round->save();

        $this->estimator->onRoundStarted($stream, $round);

        return null;
    }

    private function roundEnded(Stream $stream, FeedEvent $event): ?string
    {
        $multiplier = Multiplier::normalize((string) $event->payload['multiplier']);
        $round = Round::query()->firstOrNew(['stream_id' => $stream->id, 'external_round_id' => $event->external_round_id]);

        if ($round->state === Round::STATE_CLOSED) {
            return Multiplier::equals((string) $round->final_multiplier, $multiplier) ? 'duplicate_end' : 'conflicting_final_multiplier';
        }

        $round->fill([
            'state' => Round::STATE_CLOSED,
            'final_multiplier' => $multiplier,
            'colour' => Colour::fromMultiplier($multiplier),
            'current_multiplier' => $multiplier,
            'provider_ended_at' => $event->provider_at,
            'received_ended_at' => $event->received_at,
            'provider_sequence' => $round->provider_sequence ?? ($event->payload['sequence'] ?? null),
        ]);
        $this->applyDuration($round);
        $round->save();

        if ($round->rules_evaluated_at === null) {
            $issuedAt = $event->received_at;
            $this->estimator->onRoundClosed($stream, $round, $issuedAt);
            $this->eventTiming->onRoundClosed($stream, $round, $issuedAt);
            $this->rules->onRoundClosed($stream, $round, $issuedAt);
            $round->update(['rules_evaluated_at' => CarbonImmutable::now()]);
        }

        $this->scorer->rescoreAffectedBy($round);

        return null;
    }

    /**
     * Duration only from the provider's start and end timestamps of the same round.
     */
    private function applyDuration(Round $round): void
    {
        if ($round->provider_started_at !== null && $round->provider_ended_at !== null && $round->provider_ended_at >= $round->provider_started_at) {
            $round->duration_ms = (int) $round->provider_started_at->diffInMilliseconds($round->provider_ended_at, true);
        }
    }
}
