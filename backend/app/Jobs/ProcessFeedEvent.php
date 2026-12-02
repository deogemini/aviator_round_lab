<?php

namespace App\Jobs;

use App\Feeds\FeedEventProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessFeedEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $feedEventId) {}

    public function handle(FeedEventProcessor $processor): void
    {
        $processor->process($this->feedEventId);
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [1, 2, 5, 10];
    }
}
