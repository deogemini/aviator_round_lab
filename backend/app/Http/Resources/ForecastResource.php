<?php

namespace App\Http\Resources;

use App\Forecasting\RuleRegistry;
use App\Models\Forecast;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Forecast
 */
class ForecastResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rule = app(RuleRegistry::class)->get($this->rule_code);

        return [
            'id' => $this->id,
            'rule_code' => $this->rule_code,
            'rule_title' => $rule->title(),
            'rule_version' => $this->ruleVersion?->version,
            'variant' => $this->variant,
            'mode' => $this->mode->value,
            'state' => $this->state->value,
            'unscored_reason' => $this->unscored_reason,
            'kind' => $this->target_kind,
            'target' => $this->target,
            'target_description' => $this->target_description,
            'window_starts_at' => $this->window_starts_at?->toIso8601ZuluString('millisecond'),
            'window_ends_at' => $this->window_ends_at?->toIso8601ZuluString('millisecond'),
            'horizon_rounds' => $this->horizon_rounds,
            'anchor_round' => $this->whenLoaded('anchorRound', fn () => $this->anchorRound ? new RoundResource($this->anchorRound) : null),
            'issued_at' => $this->issued_at->toIso8601ZuluString('millisecond'),
            'scored_at' => $this->scored_at?->toIso8601ZuluString('millisecond'),
            'revision_count' => $this->revision_count,
            'trigger_count' => $this->whenCounted('triggers'),
            'matched_round' => $this->whenLoaded('matchedRound', fn () => $this->matchedRound ? new RoundResource($this->matchedRound) : null),
            'features' => $this->features,
            'rule' => [
                'trigger' => $rule->triggerDescription($this->ruleVersion->params),
                'target' => $rule->targetDescription($this->ruleVersion->params),
                'window' => $rule->windowDescription($this->ruleVersion->params),
                'assumptions' => $rule->assumptions($this->ruleVersion->params),
            ],
        ];
    }
}
