<?php

namespace App\Feeds;

use App\Enums\DataSource;
use App\Enums\FeedEventType;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * One event in the documented Lab feed format. Every feed source (demo, replay, operator adapters
 * and the signed push endpoint) produces these, so the processing pipeline is identical for all.
 */
final readonly class NormalizedFeedEvent
{
    public function __construct(
        public FeedEventType $type,
        public string $platformKey,
        public string $roomKey,
        public DataSource $source,
        public ?string $externalRoundId = null,
        public ?CarbonImmutable $providerAt = null,
        public ?string $multiplier = null,
        public ?int $sequence = null,
        public ?string $eventId = null,
        public ?CarbonImmutable $receivedAt = null,
        public ?string $roomLabel = null,
    ) {
        if (in_array($type, [FeedEventType::RoundStarted, FeedEventType::RoundTick, FeedEventType::RoundEnded], true) && blank($externalRoundId)) {
            throw new InvalidArgumentException('Round events require a round id.');
        }

        if ($type === FeedEventType::RoundEnded && $multiplier === null) {
            throw new InvalidArgumentException('round_ended requires the final multiplier.');
        }

        if ($multiplier !== null && ! Multiplier::isValid($multiplier)) {
            throw new InvalidArgumentException("Invalid multiplier [{$multiplier}].");
        }

        if (in_array($type, [FeedEventType::RoundStarted, FeedEventType::RoundTick, FeedEventType::Heartbeat], true) && $providerAt === null) {
            throw new InvalidArgumentException("{$type->value} requires a provider timestamp.");
        }
    }

    /**
     * Build from the documented JSON payload (see README "Live feed event format").
     *
     * @param  array{type?: string, round_id?: string|int|null, provider_ts?: string|null, multiplier?: string|null, sequence?: int|null, event_id?: string|null, room?: string, room_label?: string|null}  $data
     */
    public static function fromPayload(array $data, string $platformKey, DataSource $source, ?CarbonImmutable $receivedAt = null): self
    {
        $type = FeedEventType::tryFrom((string) ($data['type'] ?? ''));

        if ($type === null) {
            throw new InvalidArgumentException('Unknown event type.');
        }

        if (blank($data['room'] ?? null)) {
            throw new InvalidArgumentException('Events require a room.');
        }

        $providerAt = null;

        if (! blank($data['provider_ts'] ?? null)) {
            try {
                $providerAt = CarbonImmutable::parse((string) $data['provider_ts'])->utc();
            } catch (Throwable) {
                throw new InvalidArgumentException('provider_ts must be an ISO-8601 timestamp.');
            }
        }

        $multiplier = isset($data['multiplier']) ? (string) $data['multiplier'] : null;

        return new self(
            type: $type,
            platformKey: $platformKey,
            roomKey: (string) $data['room'],
            source: $source,
            externalRoundId: isset($data['round_id']) ? (string) $data['round_id'] : null,
            providerAt: $providerAt,
            multiplier: $multiplier,
            sequence: isset($data['sequence']) ? (int) $data['sequence'] : null,
            eventId: isset($data['event_id']) ? (string) $data['event_id'] : null,
            receivedAt: $receivedAt,
            roomLabel: $data['room_label'] ?? null,
        );
    }

    public function withReceivedAt(CarbonImmutable $receivedAt): self
    {
        return new self($this->type, $this->platformKey, $this->roomKey, $this->source, $this->externalRoundId, $this->providerAt, $this->multiplier, $this->sequence, $this->eventId, $receivedAt, $this->roomLabel);
    }

    /**
     * Stable key used to drop duplicate deliveries of the same event.
     */
    public function eventKey(): string
    {
        if ($this->eventId !== null) {
            return hash('sha256', 'id|'.$this->eventId);
        }

        return hash('sha256', implode('|', [
            $this->type->value,
            $this->externalRoundId ?? '',
            $this->providerAt?->format('Y-m-d\TH:i:s.vP') ?? '',
            $this->multiplier !== null ? Multiplier::normalize($this->multiplier) : '',
            $this->sequence ?? '',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'type' => $this->type->value,
            'room' => $this->roomKey,
            'round_id' => $this->externalRoundId,
            'provider_ts' => $this->providerAt?->format('Y-m-d\TH:i:s.v\Z'),
            'multiplier' => $this->multiplier,
            'sequence' => $this->sequence,
            'event_id' => $this->eventId,
        ];
    }
}
