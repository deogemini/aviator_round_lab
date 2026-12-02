<?php

namespace App\Forecasting\Rules;

use App\Enums\Colour;
use App\Forecasting\CoverageService;
use App\Forecasting\ForecastDraft;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Models\Stream;
use Carbon\CarbonImmutable;

/**
 * Minute 41 is forecast only when minutes 38–39 of the same hour were fully observed and
 * contained no pink. Incomplete coverage of 38–39 skips the trigger. The 38–39 slot keeps its
 * own (missed) result regardless of what happens in minute 41.
 */
class QuietMinute41Rule extends ForecastRule
{
    public function __construct(private CoverageService $coverage) {}

    public function code(): string
    {
        return 'H_PINK_41_AFTER_QUIET';
    }

    public function usesClockTime(): bool
    {
        return true;
    }

    public function title(): string
    {
        return 'Hourly pink slot — minute 41 after a pink-free 38–39';
    }

    public function triggerDescription(array $params): string
    {
        return sprintf('Minutes %02d–%02d were fully observed and no pink ended in them.', $params['quiet_start_minute'], $params['quiet_end_minute']);
    }

    public function targetDescription(array $params): string
    {
        return 'At least one pink round ends in minute 41.';
    }

    public function windowDescription(array $params): string
    {
        return sprintf('HH:%02d:00 inclusive to HH:%02d:00 exclusive, %s time.', $params['minute'], $params['minute'] + 1, $params['timezone']);
    }

    public function baseline(array $params): array
    {
        $quietMinutes = $params['quiet_end_minute'] - $params['quiet_start_minute'] + 1;

        return [
            'kind' => 'clock_window',
            'minutes' => 1,
            'target' => ['type' => 'colour', 'colour' => 'pink'],
            'condition' => [
                'type' => 'no_pink_before',
                'offset_minutes' => $params['minute'] - $params['quiet_start_minute'],
                'length_minutes' => $quietMinutes,
            ],
        ];
    }

    public function assumptions(array $params): array
    {
        return ['Control windows are ordinary 1-minute windows whose matching earlier 2-minute window was fully observed and pink-free.'];
    }

    public function onClock(Stream $stream, RuleVersion $version, CarbonImmutable $now): array
    {
        $params = $version->params;
        $hour = $now->setTimezone($params['timezone'])->startOfHour();
        $quietStart = $hour->addMinutes((int) $params['quiet_start_minute'])->utc();
        $quietEnd = $hour->addMinutes((int) $params['quiet_end_minute'] + 1)->utc();
        $targetStart = $hour->addMinutes((int) $params['minute'])->utc();
        $grace = (int) config('lab.scoring_grace_seconds');

        if ($now < $quietEnd->addSeconds($grace) || $now >= $targetStart) {
            return [];
        }

        if (! $this->coverage->covers($stream->id, $quietStart, $quietEnd)) {
            return [];
        }

        $pinkInQuiet = Round::query()
            ->where('stream_id', $stream->id)
            ->where('colour', Colour::Pink->value)
            ->where('provider_ended_at', '>=', $quietStart)
            ->where('provider_ended_at', '<', $quietEnd)
            ->where('received_ended_at', '<=', $now)
            ->exists();

        if ($pinkInQuiet) {
            return [];
        }

        return [new ForecastDraft(
            key: 'slot@'.$targetStart->toIso8601ZuluString(),
            kind: Forecast::KIND_CLOCK_MINUTE,
            target: ['type' => 'colour', 'colour' => 'pink'],
            targetDescription: 'at least one pink round ends in minute 41',
            windowStartsAt: $targetStart,
            windowEndsAt: $targetStart->addMinute(),
            features: ['quiet_window' => [$quietStart->toIso8601ZuluString(), $quietEnd->toIso8601ZuluString()], 'quiet_window_pinks' => 0],
        )];
    }
}
