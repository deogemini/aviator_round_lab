<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pushed to Flutter over Reverb on the private channel "private-lab.stream.{id}" (signed-in users).
 * Contains no secrets; clients refetch details over the API on non-tick updates.
 */
class StreamUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public int $streamId, public string $kind, public array $data) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("lab.stream.{$this->streamId}");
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
