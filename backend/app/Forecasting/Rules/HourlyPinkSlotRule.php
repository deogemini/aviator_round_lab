<?php

namespace App\Forecasting\Rules;

use App\Forecasting\ForecastDraft;
use App\Models\Forecast;
use App\Models\RuleVersion;
use App\Models\Stream;
use Carbon\CarbonImmutable;

/**
 * Screenshot strategy A: at least one pink round ends inside a fixed minute range every hour.
 * "20–22" means HH:20:00 inclusive through HH:23:00 exclusive, in the rule version's timezone.
 * The forecast for the next occurrence is issued before that window opens.
 */
class HourlyPinkSlotRule extends ForecastRule
{
    public function __construct(private string $code) {}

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
        $params = config("lab.rules.{$this->code}.params");

        return sprintf('Hourly pink slot — minutes %02d–%02d', $params['start_minute'], $params['end_minute']);
    }

    public function triggerDescription(array $params): string
    {
        return 'Scheduled every hour (no round trigger). Issued before the window opens.';
    }

    public function targetDescription(array $params): string
    {
        return 'At least one pink round (10.00x or higher) ends in the window, by official end timestamp.';
    }

    public function windowDescription(array $params): string
    {
        return sprintf('HH:%02d:00 inclusive to HH:%02d:00 exclusive, %s time, every hour.', $params['start_minute'], $params['end_minute'] + 1, $params['timezone']);
    }

    public function baseline(array $params): array
    {
        return [
            'kind' => 'clock_window',
            'minutes' => $params['end_minute'] - $params['start_minute'] + 1,
            'target' => ['type' => 'colour', 'colour' => 'pink'],
        ];
    }

    public function assumptions(array $params): array
    {
        return ['Every fully observed hour is retained; no hour is excluded as "bad".', "Experiment timezone {$params['timezone']} is saved with this rule version."];
    }

    public function onClock(Stream $stream, RuleVersion $version, CarbonImmutable $now): array
    {
        $params = $version->params;
        [$start, $end] = $this->windowForHour($now, $params);

        if ($now >= $start) {
            [$start, $end] = $this->windowForHour($now->addHour(), $params);
        }

        return [new ForecastDraft(
            key: 'slot@'.$start->toIso8601ZuluString(),
            kind: Forecast::KIND_CLOCK_MINUTE,
            target: ['type' => 'colour', 'colour' => 'pink'],
            targetDescription: 'at least one pink round ends in this window',
            windowStartsAt: $start,
            windowEndsAt: $end,
        )];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function windowForHour(CarbonImmutable $at, array $params): array
    {
        $hour = $at->setTimezone($params['timezone'])->startOfHour();

        return [
            $hour->addMinutes((int) $params['start_minute'])->utc(),
            $hour->addMinutes((int) $params['end_minute'] + 1)->utc(),
        ];
    }
}
