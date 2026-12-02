<?php

namespace App\Models;

use App\Enums\Colour;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Round extends LabModel
{
    public const STATE_FLYING = 'flying';

    public const STATE_CLOSED = 'closed';

    protected function casts(): array
    {
        return [
            'colour' => Colour::class,
            'provider_started_at' => 'immutable_datetime',
            'provider_ended_at' => 'immutable_datetime',
            'received_started_at' => 'immutable_datetime',
            'received_ended_at' => 'immutable_datetime',
            'last_tick_provider_at' => 'immutable_datetime',
            'rules_evaluated_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
            'time_estimated' => 'boolean',
            'provider_sequence' => 'integer',
        ];
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(Stream::class);
    }

    /**
     * Closed rounds with a provider end time, in provider chronological order.
     */
    public function scopeClosedInOrder(Builder $query): Builder
    {
        return $query->where('state', self::STATE_CLOSED)
            ->whereNotNull('provider_ended_at')
            ->orderBy('provider_ended_at')
            ->orderBy('id');
    }
}
