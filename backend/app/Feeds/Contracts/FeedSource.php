<?php

namespace App\Feeds\Contracts;

use App\Feeds\NormalizedFeedEvent;

/**
 * Common interface for the demo generator, historical replay and documented operator adapters.
 * Sources are read-only: they only ever emit observed events.
 */
interface FeedSource
{
    public function platformKey(): string;

    public function roomKey(): string;

    /**
     * Events in provider order. A live source may block while waiting for the next event.
     *
     * @return iterable<int, NormalizedFeedEvent>
     */
    public function events(): iterable;
}
