<?php

namespace App\Models;

use App\Enums\DataSource;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saved after a round closes and before the next round starts. Holds two independent experiments
 * for the next round, each with its own scorecard:
 *  - flight duration (median / middle 50%), scored only by error in seconds;
 *  - range probabilities (SHORT / MEDIUM / FAR), scored by category accuracy and calibration.
 */
class NextRoundEstimate extends LabModel
{
    public const STATE_PENDING = 'pending';

    public const STATE_SCORED = 'scored';

    public const STATE_UNSCORED = 'unscored';

    protected function casts(): array
    {
        return [
            'mode' => DataSource::class,
            'issued_at' => 'immutable_datetime',
            'lookback_rounds' => 'integer',
            'historical_n' => 'integer',
            'historical_median_ms' => 'integer',
            'historical_p25_ms' => 'integer',
            'historical_p75_ms' => 'integer',
            'feature_n' => 'integer',
            'feature_median_ms' => 'integer',
            'feature_p25_ms' => 'integer',
            'feature_p75_ms' => 'integer',
            'actual_ms' => 'integer',
            'range_baseline' => 'array',
            'range_baseline_n' => 'integer',
            'range_feature' => 'array',
            'range_feature_n' => 'integer',
            'range_feature_context' => 'array',
        ];
    }

    public function afterRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'after_round_id');
    }

    public function targetRound(): BelongsTo
    {
        return $this->belongsTo(Round::class, 'target_round_id');
    }
}
