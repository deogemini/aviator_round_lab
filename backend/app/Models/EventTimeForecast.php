<?php

namespace App\Models;

use App\Enums\DataSource;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Estimated time of next event above 7x": a timing forecast scored only by error in seconds.
 */
class EventTimeForecast extends LabModel
{
    public const EXPERIMENT_ABOVE_7X = 'E_TWO_ABOVE_7X';

    protected function casts(): array
    {
        return [
            'mode' => DataSource::class,
            'first_at' => 'immutable_datetime',
            'second_at' => 'immutable_datetime',
            'issued_at' => 'immutable_datetime',
            'predicted_at' => 'immutable_datetime',
            'baseline_predicted_at' => 'immutable_datetime',
            'actual_at' => 'immutable_datetime',
            'error_ms' => 'integer',
            'baseline_error_ms' => 'integer',
            'baseline_interval_n' => 'integer',
        ];
    }

    public function firstRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'first_round_id');
    }

    public function secondRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'second_round_id');
    }

    public function actualRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'actual_round_id');
    }
}
