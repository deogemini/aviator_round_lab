<?php

namespace App\Feeds\Contracts;

/**
 * A live operator integration. An adapter must only be marked available when it is backed by
 * operator documentation and configured credentials; availability never implies a live feed.
 */
interface OperatorAdapter
{
    public function platformKey(): string;

    public function displayName(): string;

    /**
     * One of: shared_feed, account_linked, or null when no supported integration exists.
     */
    public function mode(): ?string;

    public function isAvailable(): bool;

    public function unavailableReason(): ?string;

    /**
     * @return array<string, string> room key => label
     */
    public function rooms(): array;
}
