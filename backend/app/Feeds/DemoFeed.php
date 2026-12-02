<?php

namespace App\Feeds;

use App\Enums\DataSource;
use App\Enums\FeedEventType;
use App\Feeds\Contracts\FeedSource;
use Carbon\CarbonImmutable;
use Generator;

/**
 * Emits an endless, deterministic schedule of demo events starting at a given round index and time.
 * Provider timestamps are the scheduled times; the runner stamps the arrival time.
 */
class DemoFeed implements FeedSource
{
    public const HEARTBEAT_MS = 2000;

    public const TICK_MS = 1000;

    public function __construct(
        private DemoRoundGenerator $generator,
        private string $roomKey,
        private int $startIndex,
        private CarbonImmutable $startAt,
        private ?int $roundLimit = null,
        private string $platformKey = 'demo',
    ) {}

    public function platformKey(): string
    {
        return $this->platformKey;
    }

    public function roomKey(): string
    {
        return $this->roomKey;
    }

    /**
     * @return Generator<int, NormalizedFeedEvent>
     */
    public function events(): Generator
    {
        $cursor = $this->startAt;
        $sequence = $this->startIndex;

        for ($index = $this->startIndex; $this->roundLimit === null || $index < $this->startIndex + $this->roundLimit; $index++) {
            $round = $this->generator->round($index);

            for ($ms = 0; $ms < DemoRoundGenerator::BETTING_PHASE_MS; $ms += self::HEARTBEAT_MS) {
                yield $this->event(FeedEventType::Heartbeat, null, $cursor->addMilliseconds($ms));
            }

            $startAt = $cursor->addMilliseconds(DemoRoundGenerator::BETTING_PHASE_MS);
            yield $this->event(FeedEventType::RoundStarted, $round['round_id'], $startAt, null, $sequence);

            for ($ms = self::TICK_MS; $ms < $round['flight_ms']; $ms += self::TICK_MS) {
                yield $this->event(FeedEventType::RoundTick, $round['round_id'], $startAt->addMilliseconds($ms), DemoRoundGenerator::multiplierAt($ms, $round['multiplier']), $sequence);
            }

            $endAt = $startAt->addMilliseconds($round['flight_ms']);
            yield $this->event(FeedEventType::RoundEnded, $round['round_id'], $endAt, $round['multiplier'], $sequence);

            $sequence++;
            $cursor = $endAt->addMilliseconds(1000);
        }
    }

    private function event(FeedEventType $type, ?string $roundId, CarbonImmutable $at, ?string $multiplier = null, ?int $sequence = null): NormalizedFeedEvent
    {
        return new NormalizedFeedEvent(
            type: $type,
            platformKey: $this->platformKey,
            roomKey: $this->roomKey,
            source: DataSource::Demo,
            externalRoundId: $roundId,
            providerAt: $at,
            multiplier: $multiplier,
            sequence: $sequence,
        );
    }
}
