<?php

namespace App\Http\Resources;

use App\Models\Round;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Round
 */
class RoundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'round_id' => $this->external_round_id,
            'sequence' => $this->provider_sequence,
            'state' => $this->state,
            'current_multiplier' => $this->current_multiplier !== null ? (string) $this->current_multiplier : null,
            'final_multiplier' => $this->final_multiplier !== null ? (string) $this->final_multiplier : null,
            'colour' => $this->colour?->value,
            'colour_label' => $this->colour?->label(),
            'duration_ms' => $this->duration_ms,
            'duration_available' => $this->duration_ms !== null,
            'time_estimated' => (bool) $this->time_estimated,
            'provider_started_at' => $this->provider_started_at?->toIso8601ZuluString('millisecond'),
            'provider_ended_at' => $this->provider_ended_at?->toIso8601ZuluString('millisecond'),
            'received_started_at' => $this->received_started_at?->toIso8601ZuluString('millisecond'),
            'received_ended_at' => $this->received_ended_at?->toIso8601ZuluString('millisecond'),
            'last_tick_at' => $this->last_tick_provider_at?->toIso8601ZuluString('millisecond'),
        ];
    }
}
