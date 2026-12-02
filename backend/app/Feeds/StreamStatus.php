<?php

namespace App\Feeds;

use App\Enums\DataSource;
use App\Models\PlatformConnection;
use App\Models\Stream;
use Carbon\CarbonImmutable;

/**
 * Connection status for a stream. "Live" requires an available integration AND fresh valid
 * events for this exact platform and room. Authorization alone never shows Live.
 */
class StreamStatus
{
    public function __construct(private PlatformRegistry $platforms) {}

    /**
     * @return array{code: string, label: string, is_live: bool, is_fresh: bool, last_received_at: string|null, stale_after_seconds: int}
     */
    public function for(Stream $stream, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stale = (int) config('lab.feed_stale_seconds');
        $fresh = $stream->last_received_at !== null && $now->diffInSeconds($stream->last_received_at, true) <= $stale;

        [$code, $label] = match ($stream->source) {
            DataSource::Demo => $fresh ? ['demo_receiving', 'Demo feed receiving'] : ($stream->last_received_at ? ['demo_stale', 'Demo feed stopped or stale'] : ['demo_idle', 'Demo feed not running']),
            DataSource::Replay => ['replay', 'Historical replay (not live)'],
            DataSource::Live => $this->liveStatus($stream, $fresh),
        };

        return [
            'code' => $code,
            'label' => $label,
            'is_live' => $code === 'live',
            'is_fresh' => $fresh,
            'last_received_at' => $stream->last_received_at?->toIso8601ZuluString('millisecond'),
            'stale_after_seconds' => $stale,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function liveStatus(Stream $stream, bool $fresh): array
    {
        $operator = $this->platforms->operator($stream->platform_key);

        if ($operator === null || ! $operator->isAvailable()) {
            return ['unavailable', 'Integration unavailable'];
        }

        if ($fresh) {
            return ['live', 'Live'];
        }

        if ($stream->last_received_at !== null) {
            return ['stale', 'Not live — no fresh events'];
        }

        $connection = PlatformConnection::query()->where('platform_key', $stream->platform_key)->first();

        return $operator->mode() === 'account_linked' && $connection?->status === 'authorized'
            ? ['authorized_waiting', 'Authorized — waiting for feed events']
            : ['waiting', 'Waiting for feed events'];
    }
}
