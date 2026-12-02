<?php

namespace App\Http\Resources;

use App\Models\EventTimeForecast;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EventTimeForecast
 */
class EventTimeForecastResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => 'Estimated time of next event above 7x',
            'state' => $this->state,
            'unscored_reason' => $this->unscored_reason,
            'first_at' => $this->first_at->toIso8601ZuluString('millisecond'),
            'second_at' => $this->second_at->toIso8601ZuluString('millisecond'),
            'issued_at' => $this->issued_at->toIso8601ZuluString('millisecond'),
            'predicted_at' => $this->predicted_at->toIso8601ZuluString('millisecond'),
            'baseline_predicted_at' => $this->baseline_predicted_at?->toIso8601ZuluString('millisecond'),
            'baseline_interval_n' => $this->baseline_interval_n,
            'actual_at' => $this->actual_at?->toIso8601ZuluString('millisecond'),
            'error_seconds' => $this->error_ms !== null ? round($this->error_ms / 1000, 2) : null,
            'baseline_error_seconds' => $this->baseline_error_ms !== null ? round($this->baseline_error_ms / 1000, 2) : null,
        ];
    }
}
