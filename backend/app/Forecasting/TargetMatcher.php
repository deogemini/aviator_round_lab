<?php

namespace App\Forecasting;

use App\Enums\Colour;
use App\Models\Round;
use App\Support\Multiplier;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Evaluates a forecast target against the rounds in its window.
 *
 * Supported targets:
 *  - {"type":"colour","colour":"pink"}                       at least one round of that colour
 *  - {"type":"at_least","value":"50.00"}                     at least one round >= value
 *  - {"type":"above","value":"20.00"}                        at least one round strictly > value
 *  - {"type":"colour_counts","counts":{"purple":3,"blue":3}} exact colour counts across the window
 */
final class TargetMatcher
{
    /**
     * @param  array<string, mixed>  $target
     * @param  Collection<int, Round>|array<int, array{multiplier: string}>  $rounds
     * @return array{hit: bool, matched_index: int|null}
     */
    public static function evaluate(array $target, Collection|array $rounds): array
    {
        $multipliers = collect($rounds)->map(fn ($round) => is_array($round) ? $round['multiplier'] : (string) $round->final_multiplier)->values();

        if ($target['type'] === 'colour_counts') {
            $counts = $multipliers->countBy(fn (string $m) => Colour::fromMultiplier($m)->value);

            foreach ($target['counts'] as $colour => $required) {
                if (($counts[$colour] ?? 0) !== (int) $required) {
                    return ['hit' => false, 'matched_index' => null];
                }
            }

            $expectedTotal = array_sum($target['counts']);

            return ['hit' => $multipliers->count() === $expectedTotal, 'matched_index' => null];
        }

        foreach ($multipliers as $index => $multiplier) {
            if (self::single($target, $multiplier)) {
                return ['hit' => true, 'matched_index' => $index];
            }
        }

        return ['hit' => false, 'matched_index' => null];
    }

    /**
     * @param  array<string, mixed>  $target
     */
    public static function single(array $target, string $multiplier): bool
    {
        return match ($target['type']) {
            'colour' => Colour::fromMultiplier($multiplier)->value === $target['colour'],
            'at_least' => Multiplier::atLeast($multiplier, $target['value']),
            'above' => bccomp(Multiplier::normalize($multiplier), Multiplier::normalize($target['value']), 2) > 0,
            default => throw new InvalidArgumentException("Unsupported single-round target [{$target['type']}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $target
     */
    public static function describe(array $target): string
    {
        return match ($target['type']) {
            'colour' => 'at least one '.$target['colour'].' round',
            'at_least' => 'at least one round of '.$target['value'].'x or higher',
            'above' => 'at least one round strictly above '.$target['value'].'x',
            'colour_counts' => 'exactly '.collect($target['counts'])->map(fn ($n, $c) => "{$n} {$c}")->implode(' and '),
            default => $target['type'],
        };
    }
}
