<?php

namespace App\Jobs;

use App\Feeds\FeedEventProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessRoundTick implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $streamId,
        public string $roundId,
        public CarbonImmutable $providerAt,
        public string $multiplier,
        public CarbonImmutable $receivedAt,
        public ?int $sequence = null,
    ) {}

    public function handle(FeedEventProcessor $processor): void
    {
        $processor->processTick($this->streamId, $this->roundId, $this->providerAt, $this->multiplier, $this->receivedAt, $this->sequence);
    }
}
