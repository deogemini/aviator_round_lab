<?php

namespace App\Forecasting\Rules;

/**
 * S4: repeating purple–purple–blue pattern. Kept disabled: the source does not define the batch
 * boundaries or the target positions, so no forecast is issued until a researcher defines them.
 * The 5.00x and pink outcomes are registered as separate rules.
 */
class PurplePurpleBlueRule extends ForecastRule
{
    public function __construct(private string $code) {}

    public function code(): string
    {
        return $this->code;
    }

    public function title(): string
    {
        $target = config("lab.rules.{$this->code}.params.target_min_multiplier");

        return "S4 — Purple–purple–blue pattern → {$target}x+ (disabled)";
    }

    public function triggerDescription(array $params): string
    {
        return 'Repeating purple–purple–blue batches. Batch boundaries: '.($params['batch_definition'] ?? 'not defined').'.';
    }

    public function targetDescription(array $params): string
    {
        return "A round of {$params['target_min_multiplier']}x or higher at the defined target positions.";
    }

    public function windowDescription(array $params): string
    {
        return 'Within three batches. Target positions: '.($params['target_positions'] ?? 'not defined').'.';
    }

    public function missingDefinition(array $params): ?string
    {
        return 'Disabled until batch boundaries and target positions are defined, and an evaluator for that definition is added.';
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'rounds', 'horizon' => 9, 'target' => ['type' => 'at_least', 'value' => $params['target_min_multiplier']]];
    }
}
