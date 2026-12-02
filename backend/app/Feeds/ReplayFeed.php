<?php

namespace App\Feeds;

use App\Enums\DataSource;
use App\Enums\FeedEventType;
use App\Feeds\Contracts\FeedSource;
use Carbon\CarbonImmutable;
use Generator;
use RuntimeException;

/**
 * Replays a CSV of completed rounds (columns: round_id, started_at, ended_at, multiplier).
 * started_at may be blank. Events are emitted in provider order and stamped as received at their
 * provider time, so every forecast is issued only from data that existed at that moment.
 * All output is labelled as replay and never mixed with live statistics.
 */
class ReplayFeed implements FeedSource
{
    public function __construct(
        private string $path,
        private string $platformKey,
        private string $roomKey,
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
        $events = [];

        foreach ($this->rows() as $row) {
            if ($row['started_at'] !== null) {
                $events[] = $this->event(FeedEventType::RoundStarted, $row['round_id'], $row['started_at']);
            }

            $events[] = $this->event(FeedEventType::RoundEnded, $row['round_id'], $row['ended_at'], $row['multiplier']);
        }

        usort($events, fn (NormalizedFeedEvent $a, NormalizedFeedEvent $b) => $a->providerAt <=> $b->providerAt);

        foreach ($events as $event) {
            yield $event;
        }
    }

    /**
     * @return array<int, array{round_id: string, started_at: ?CarbonImmutable, ended_at: CarbonImmutable, multiplier: string}>
     */
    private function rows(): array
    {
        $handle = fopen($this->path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Cannot open replay file [{$this->path}].");
        }

        $header = array_map('trim', fgetcsv($handle, escape: '\\') ?: []);
        $rows = [];

        while (($line = fgetcsv($handle, escape: '\\')) !== false) {
            if ($line === [null]) {
                continue;
            }

            $row = array_combine($header, array_map('trim', $line));
            $rows[] = [
                'round_id' => $row['round_id'],
                'started_at' => $row['started_at'] !== '' ? CarbonImmutable::parse($row['started_at'])->utc() : null,
                'ended_at' => CarbonImmutable::parse($row['ended_at'])->utc(),
                'multiplier' => $row['multiplier'],
            ];
        }

        fclose($handle);

        return $rows;
    }

    private function event(FeedEventType $type, string $roundId, CarbonImmutable $at, ?string $multiplier = null): NormalizedFeedEvent
    {
        return new NormalizedFeedEvent(
            type: $type,
            platformKey: $this->platformKey,
            roomKey: $this->roomKey,
            source: DataSource::Replay,
            externalRoundId: $roundId,
            providerAt: $at,
            multiplier: $multiplier,
            receivedAt: $at,
        );
    }
}
