<?php

namespace App\Models;

use App\Enums\DataSource;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stream extends LabModel
{
    protected function casts(): array
    {
        return [
            'source' => DataSource::class,
            'last_received_at' => 'immutable_datetime',
            'last_provider_at' => 'immutable_datetime',
            'demo_next_index' => 'integer',
            'order_only' => 'boolean',
        ];
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class);
    }

    public function forecasts(): HasMany
    {
        return $this->hasMany(Forecast::class);
    }

    public function coverageIntervals(): HasMany
    {
        return $this->hasMany(CoverageInterval::class);
    }

    public function nextRoundEstimates(): HasMany
    {
        return $this->hasMany(NextRoundEstimate::class);
    }

    public static function resolve(string $platformKey, string $roomKey, DataSource $source, ?string $roomLabel = null): self
    {
        $stream = self::query()->firstOrCreate(
            ['platform_key' => $platformKey, 'room_key' => $roomKey, 'source' => $source->value],
            ['room_label' => $roomLabel ?? $roomKey],
        );

        return $stream->wasRecentlyCreated ? $stream->refresh() : $stream;
    }
}
