<?php

namespace Tests\Concerns;

use App\Enums\DataSource;
use App\Enums\FeedEventType;
use App\Feeds\FeedIngestor;
use App\Feeds\NormalizedFeedEvent;
use App\Forecasting\RuleRegistry;
use App\Models\Round;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Drives the real ingestion pipeline synchronously with explicit provider and arrival times.
 * The test clock is moved to each event's arrival time, exactly as a live worker would see it.
 */
trait DrivesFeed
{
    protected string $platform = 'demo';

    protected string $room = 'test-room';

    protected DataSource $source = DataSource::Replay;

    protected int $sequence = 0;

    protected function bootRules(?array $only = null): void
    {
        $rules = config('lab.rules');

        if ($only !== null) {
            foreach ($rules as $code => $definition) {
                $rules[$code]['enabled'] = in_array($code, $only, true) && $definition['enabled'];
            }

            config(['lab.rules' => $rules]);
        }

        app(RuleRegistry::class)->ensureDefaults();
    }

    protected function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time)->utc();
    }

    protected function send(FeedEventType $type, ?string $roundId, ?string $providerAt, ?string $multiplier = null, ?string $receivedAt = null, ?int $sequence = null, ?string $room = null, ?string $eventId = null): array
    {
        $received = $this->at($receivedAt ?? $providerAt ?? throw new \LogicException('Need a provider or received time.'));
        CarbonImmutable::setTestNow($received);
        Carbon::setTestNow($received);

        return app(FeedIngestor::class)->ingest(new NormalizedFeedEvent(
            type: $type,
            platformKey: $this->platform,
            roomKey: $room ?? $this->room,
            source: $this->source,
            externalRoundId: $roundId,
            providerAt: $providerAt !== null ? $this->at($providerAt) : null,
            multiplier: $multiplier,
            sequence: $sequence,
            eventId: $eventId,
            receivedAt: $received,
        ), sync: true);
    }

    protected function heartbeat(string $at, ?string $room = null): void
    {
        $this->send(FeedEventType::Heartbeat, null, $at, room: $room);
    }

    /**
     * Heartbeats every $step seconds from $from to $to inclusive (keeps coverage continuous).
     */
    protected function heartbeats(string $from, string $to, int $step = 5): void
    {
        for ($t = $this->at($from); $t <= $this->at($to); $t = $t->addSeconds($step)) {
            $this->heartbeat($t->toIso8601ZuluString('millisecond'));
        }
    }

    /**
     * A complete round: start at $startedAt, end $durationSeconds later with $multiplier.
     */
    protected function round(string $roundId, string $startedAt, float $durationSeconds, string $multiplier, ?string $room = null): Round
    {
        $start = $this->at($startedAt);
        $end = $start->addMilliseconds((int) round($durationSeconds * 1000));
        $sequence = $this->sequence++;

        $this->send(FeedEventType::RoundStarted, $roundId, $start->toIso8601ZuluString('millisecond'), sequence: $sequence, room: $room);
        $this->send(FeedEventType::RoundEnded, $roundId, $end->toIso8601ZuluString('millisecond'), $multiplier, sequence: $sequence, room: $room);

        return $this->roundModel($roundId, $room);
    }

    /**
     * A round that only reports its end (no start event).
     */
    protected function ending(string $roundId, string $endedAt, string $multiplier, ?string $receivedAt = null): Round
    {
        $this->send(FeedEventType::RoundEnded, $roundId, $endedAt, $multiplier, $receivedAt);

        return $this->roundModel($roundId);
    }

    /**
     * Consecutive rounds, one every $spacing seconds, each lasting 2 seconds.
     *
     * @param  array<int, string>  $multipliers
     * @return array<int, Round>
     */
    protected function sequenceOfRounds(string $prefix, string $firstStart, array $multipliers, int $spacing = 10): array
    {
        $rounds = [];
        $start = $this->at($firstStart);

        foreach ($multipliers as $i => $multiplier) {
            $rounds[] = $this->round("{$prefix}-{$i}", $start->addSeconds($i * $spacing)->toIso8601ZuluString('millisecond'), 2, $multiplier);
        }

        return $rounds;
    }

    protected function stream(?string $room = null): Stream
    {
        return Stream::query()->where('platform_key', $this->platform)->where('room_key', $room ?? $this->room)->where('source', $this->source->value)->firstOrFail();
    }

    protected function roundModel(string $roundId, ?string $room = null): Round
    {
        return Round::query()->where('stream_id', $this->stream($room)->id)->where('external_round_id', $roundId)->firstOrFail();
    }

    protected function tearDownDrivesFeed(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
    }
}
