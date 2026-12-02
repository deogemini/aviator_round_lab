<?php

namespace App\Feeds;

use App\Enums\DataSource;
use App\Feeds\Operators\ConfiguredOperatorAdapter;
use App\Models\PlatformConnection;
use App\Models\Stream;

class PlatformRegistry
{
    public function operator(string $platformKey): ?ConfiguredOperatorAdapter
    {
        $config = config("lab.platforms.{$platformKey}");

        if ($config === null || in_array($config['mode'] ?? null, ['demo', 'import'], true)) {
            return null;
        }

        return new ConfiguredOperatorAdapter($platformKey, $config);
    }

    public function isDemo(string $platformKey): bool
    {
        return config("lab.platforms.{$platformKey}.mode") === 'demo';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function describeAll(): array
    {
        $platforms = [];

        foreach (config('lab.platforms') as $key => $config) {
            $platforms[] = $this->describe($key);
        }

        return $platforms;
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(string $key): array
    {
        $config = config("lab.platforms.{$key}");

        if ($this->isDemo($key)) {
            return [
                'key' => $key,
                'name' => $config['name'],
                'mode' => 'demo',
                'available' => true,
                'availability_label' => 'Demo data (simulated, not a real game)',
                'unavailable_reason' => null,
                'connection_status' => null,
                'rooms' => $this->rooms($key, DataSource::Demo, $config['rooms']),
            ];
        }

        if (($config['mode'] ?? null) === 'import') {
            return [
                'key' => $key,
                'name' => $config['name'],
                'mode' => 'import',
                'available' => true,
                'availability_label' => 'Your imported history (replay, not live)',
                'unavailable_reason' => null,
                'connection_status' => null,
                'rooms' => Stream::query()
                    ->where('source', DataSource::Replay->value)
                    ->orderBy('room_label')
                    ->get()
                    ->map(fn (Stream $stream) => [
                        'stream_id' => $stream->id,
                        'room_key' => $stream->room_key,
                        'room_label' => $stream->room_label,
                        'source' => $stream->source->value,
                        'order_only' => (bool) $stream->order_only,
                    ])->all(),
            ];
        }

        $operator = $this->operator($key);
        $connection = PlatformConnection::query()->where('platform_key', $key)->first();

        return [
            'key' => $key,
            'name' => $operator->displayName(),
            'mode' => $operator->mode(),
            'available' => $operator->isAvailable(),
            'availability_label' => $operator->isAvailable() ? 'Integration configured' : 'Integration unavailable',
            'unavailable_reason' => $operator->unavailableReason(),
            'connection_status' => $operator->mode() === 'account_linked' ? ($connection?->status ?? 'not_connected') : null,
            'rooms' => $operator->isAvailable() ? $this->rooms($key, DataSource::Live, $operator->rooms()) : [],
        ];
    }

    /**
     * Configured rooms plus rooms discovered from received events.
     *
     * @param  array<string, string>  $configured
     * @return array<int, array<string, mixed>>
     */
    private function rooms(string $platformKey, DataSource $source, array $configured): array
    {
        $streams = Stream::query()
            ->where('platform_key', $platformKey)
            ->where('source', $source->value)
            ->get()
            ->keyBy('room_key');

        foreach ($configured as $roomKey => $label) {
            if (! $streams->has($roomKey)) {
                $streams->put($roomKey, Stream::resolve($platformKey, $roomKey, $source, $label));
            }
        }

        return $streams->values()->map(fn (Stream $stream) => [
            'stream_id' => $stream->id,
            'room_key' => $stream->room_key,
            'room_label' => $stream->room_label,
            'source' => $stream->source->value,
        ])->all();
    }
}
