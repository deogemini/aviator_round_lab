<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pushed to Flutter over Reverb on the public channel "lab.stream.{id}".
 * Contains no secrets; clients refetch details over the API on non-tick updates.
 */
class StreamUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public int $streamId, public string $kind, public array $data) {}

    public function broadcastOn(): Channel
    {
        return new Channel("lab.stream.{$this->streamId}");
    }

    public function broadcastAs(): string
    {
        return 'stream.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['kind' => $this->kind, 'data' => $this->data, 'sent_at' => now()->toIso8601ZuluString('millisecond')];
    }
}
