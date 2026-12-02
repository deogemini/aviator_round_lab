<?php

namespace App\Feeds;

use App\Enums\FeedEventType;
use App\Jobs\ProcessFeedEvent;
use App\Jobs\ProcessRoundTick;
use App\Models\FeedEvent;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Entry point for every feed. Stamps the arrival time, drops duplicate deliveries via a unique
 * event key, stores the raw event and queues it for processing. Ticks are not stored.
 */
class FeedIngestor
{
    public const ACCEPTED = 'accepted';

    public const DUPLICATE = 'duplicate';

    /**
     * @return array{status: string, stream_id: int, feed_event_id: int|null}
     */
    public function ingest(NormalizedFeedEvent $event, bool $sync = false): array
    {
        $receivedAt = $event->receivedAt ?? CarbonImmutable::now();
        $stream = Stream::resolve($event->platformKey, $event->roomKey, $event->source, $event->roomLabel);

        if ($event->type === FeedEventType::RoundTick) {
            $job = new ProcessRoundTick($stream->id, $event->externalRoundId, $event->providerAt, (string) $event->multiplier, $receivedAt, $event->sequence);
            $sync ? dispatch_sync($job) : dispatch($job);

            return ['status' => self::ACCEPTED, 'stream_id' => $stream->id, 'feed_event_id' => null];
        }

        $inserted = DB::table('feed_events')->insertOrIgnore([
            'stream_id' => $stream->id,
            'event_key' => $event->eventKey(),
            'type' => $event->type->value,
            'external_round_id' => $event->externalRoundId,
            'provider_at' => $event->providerAt?->format('Y-m-d H:i:s.vP'),
            'received_at' => $receivedAt->format('Y-m-d H:i:s.vP'),
            'payload' => json_encode($event->toPayload()),
            'created_at' => now(),
        ]);

        if ($inserted === 0) {
            return ['status' => self::DUPLICATE, 'stream_id' => $stream->id, 'feed_event_id' => null];
        }

        $id = (int) FeedEvent::query()->where('stream_id', $stream->id)->where('event_key', $event->eventKey())->value('id');
        $sync ? dispatch_sync(new ProcessFeedEvent($id)) : dispatch(new ProcessFeedEvent($id));

        return ['status' => self::ACCEPTED, 'stream_id' => $stream->id, 'feed_event_id' => $id];
    }
}
