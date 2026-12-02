<?php

namespace App\Forecasting\Rules;

use App\Forecasting\ForecastDraft;
use App\Forecasting\RoundHistory;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;

/**
 * Rule A: a purple (or pink) round ending in minute M forecasts at least one round of the same
 * colour ending in minute M+3. Several triggers aimed at the same minute share one forecast.
 */
class ColourRecurrenceRule extends ForecastRule
{
    public function __construct(private string $code, private string $colour) {}

    public function code(): string
    {
        return $this->code;
    }

    public function usesClockTime(): bool
    {
        return true;
    }

    public function title(): string
    {
        return 'Rule A — '.ucfirst($this->colour).' recurs three minutes later';
    }

    public function triggerDescription(array $params): string
    {
        return "A {$params['colour']} round ends (official end timestamp).";
    }

    public function targetDescription(array $params): string
    {
        return "At least one {$params['colour']} round ends in the target minute.";
    }

    public function windowDescription(array $params): string
    {
        return "The clock minute {$params['minute_offset']} minutes after the trigger's minute: HH:MM+{$params['minute_offset']}:00 inclusive to the next minute exclusive.";
    }

    public function baseline(array $params): array
    {
        return ['kind' => 'clock_window', 'minutes' => 1, 'target' => ['type' => 'colour', 'colour' => $params['colour']]];
    }

    public function onRoundClosed(Round $round, RoundHistory $history, RuleVersion $version, CarbonImmutable $issuedAt): array
    {
        $params = $version->params;

        if ($round->colour?->value !== $params['colour'] || $round->provider_ended_at === null) {
            return [];
        }

        $start = $round->provider_ended_at->startOfMinute()->addMinutes((int) $params['minute_offset']);

        return [new ForecastDraft(
            key: $params['colour'].'@'.$start->toIso8601ZuluString(),
            kind: Forecast::KIND_CLOCK_MINUTE,
            target: ['type' => 'colour', 'colour' => $params['colour']],
            targetDescription: "at least one {$params['colour']} round ends in this minute",
            windowStartsAt: $start,
            windowEndsAt: $start->addMinute(),
            triggerRound: $round,
        )];
    }
}
