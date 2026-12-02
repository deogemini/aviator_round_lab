<?php

namespace App\Models;

use App\Enums\DataSource;
use App\Enums\ForecastState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Forecast extends LabModel
{
    public const KIND_CLOCK_MINUTE = 'clock_minute';

    public const KIND_NEXT_ROUNDS = 'next_rounds';

    protected function casts(): array
    {
        return [
            'mode' => DataSource::class,
            'state' => ForecastState::class,
            'target' => 'array',
            'features' => 'array',
            'issued_at' => 'immutable_datetime',
            'window_starts_at' => 'immutable_datetime',
            'window_ends_at' => 'immutable_datetime',
            'scored_at' => 'immutable_datetime',
            'horizon_rounds' => 'integer',
            'revision_count' => 'integer',
        ];
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(Stream::class);
    }

    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(RuleVersion::class);
    }

    public function anchorRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'anchor_round_id');
    }

    public function matchedRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'matched_round_id');
    }

    public function triggers(): HasMany
    {
        return $this->hasMany(ForecastTrigger::class);
    }
}
