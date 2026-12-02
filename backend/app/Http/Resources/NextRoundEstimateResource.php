<?php

namespace App\Http\Resources;

use App\Forecasting\RangeModel;
use App\Models\NextRoundEstimate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NextRoundEstimate
 */
class NextRoundEstimateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $minimum = (int) config('lab.minimum_duration_sample');

        return [
            'id' => $this->id,
            'state' => $this->state,
            'unscored_reason' => $this->unscored_reason,
            'issued_at' => $this->issued_at->toIso8601ZuluString('millisecond'),
            'after_round_id' => $this->afterRound?->external_round_id,
            'target_round_id' => $this->targetRound?->external_round_id,
            'duration' => [
                'label' => 'Historical flight-duration estimate',
                'sample_size' => $this->historical_n,
                'insufficient_data' => $this->historical_median_ms === null,
                'minimum_sample' => $minimum,
                'median_ms' => $this->historical_median_ms,
                'p25_ms' => $this->historical_p25_ms,
                'p75_ms' => $this->historical_p75_ms,
                'feature_label' => 'Feature-based estimate (rounds after the same colour)',
                'feature_key' => $this->feature_key,
                'feature_sample_size' => $this->feature_n,
                'feature_median_ms' => $this->feature_median_ms,
                'feature_p25_ms' => $this->feature_p25_ms,
                'feature_p75_ms' => $this->feature_p75_ms,
                'actual_ms' => $this->actual_ms,
            ],
            'range' => [
                'label' => 'Next-round range forecast',
                'baseline' => $this->range_baseline,
                'baseline_n' => $this->range_baseline_n,
                'baseline_prediction' => $this->range_baseline ? RangeModel::predicted($this->range_baseline) : null,
                'feature' => $this->range_feature,
                'feature_n' => $this->range_feature_n,
                'feature_prediction' => $this->range_feature ? RangeModel::predicted($this->range_feature) : null,
                'feature_context' => $this->range_feature_context,
                'actual_category' => $this->actual_category,
                'insufficient_data' => $this->range_baseline === null,
            ],
        ];
    }
}
