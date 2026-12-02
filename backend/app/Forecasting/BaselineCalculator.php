<?php

namespace App\Forecasting;

use App\Models\Round;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Matched baselines: the same target over ordinary windows of the same length, in the same room
 * and evaluation period, counting only fully observed windows.
 */
class BaselineCalculator
{
    /**
     * @var array<string, array{rate: float|null, windows: int, hits: int}>
     */
    private array $memo = [];

    public function __construct(private CoverageService $coverage) {}

    /**
     * @param  array{kind: string, minutes?: int, horizon?: int, target: array<string, mixed>, condition?: array<string, mixed>|null}  $spec
     * @return array{rate: float|null, windows: int, hits: int}
     */
    public function compute(int $streamId, CarbonImmutable $from, CarbonImmutable $to, array $spec): array
    {
        $key = md5(json_encode([$streamId, $from->toIso8601String(), $to->toIso8601String(), $spec]));

        return $this->memo[$key] ??= $spec['kind'] === 'clock_window'
            ? $this->clockWindows($streamId, $from, $to, (int) $spec['minutes'], $spec['target'], $spec['condition'] ?? null)
            : $this->roundWindows($streamId, $from, $to, (int) $spec['horizon'], $spec['target']);
    }

    /**
     * Every minute-aligned window of $minutes length that lies fully inside one coverage interval.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>|null  $condition
     * @return array{rate: float|null, windows: int, hits: int}
     */
    public function clockWindows(int $streamId, CarbonImmutable $from, CarbonImmutable $to, int $minutes, array $target, ?array $condition = null): array
    {
        $lookBack = $condition ? (int) $condition['offset_minutes'] : 0;
        $intervals = $this->coverage->intervals($streamId, $from->subMinutes($lookBack), $to);
        $rounds = Round::query()
            ->where('stream_id', $streamId)
            ->closedInOrder()
            ->where('provider_ended_at', '>=', $from->subMinutes($lookBack))
            ->where('provider_ended_at', '<', $to)
            ->get(['id', 'provider_ended_at', 'final_multiplier', 'colour']);

        $times = $rounds->map(fn (Round $r) => $r->provider_ended_at->getTimestampMs())->all();
        $windows = 0;
        $hits = 0;

        foreach ($intervals as $interval) {
            $start = $interval->starts_at->max($from);
            $cursor = $start->second === 0 && $start->millisecond === 0 ? $start : $start->startOfMinute()->addMinute();
            $limit = $interval->ends_at->min($to);

            for (; $cursor->addMinutes($minutes) <= $limit; $cursor = $cursor->addMinute()) {
                if ($condition !== null) {
                    $quietStart = $cursor->subMinutes((int) $condition['offset_minutes']);
                    $quietEnd = $quietStart->addMinutes((int) $condition['length_minutes']);

                    if (! CoverageService::coveredBy($intervals, $quietStart, $quietEnd)
                        || $this->slice($rounds, $times, $quietStart, $quietEnd)->contains(fn (Round $r) => $r->colour?->value === 'pink')) {
                        continue;
                    }
                }

                $windows++;
                $hits += TargetMatcher::evaluate($target, $this->slice($rounds, $times, $cursor, $cursor->addMinutes($minutes)))['hit'] ? 1 : 0;
            }
        }

        return ['rate' => $windows > 0 ? $hits / $windows : null, 'windows' => $windows, 'hits' => $hits];
    }

    /**
     * Every run of $horizon consecutive rounds (following any round) with no feed gap.
     *
     * @param  array<string, mixed>  $target
     * @return array{rate: float|null, windows: int, hits: int}
     */
    public function roundWindows(int $streamId, CarbonImmutable $from, CarbonImmutable $to, int $horizon, array $target): array
    {
        $rounds = Round::query()
            ->where('stream_id', $streamId)
            ->closedInOrder()
            ->where('provider_ended_at', '>=', $from)
            ->where('provider_ended_at', '<=', $to)
            ->get();

        if ($rounds->count() <= $horizon) {
            return ['rate' => null, 'windows' => 0, 'hits' => 0];
        }

        $intervals = $this->coverage->intervals($streamId, $from, $to);
        $flags = [0 => false];

        for ($i = 1; $i < $rounds->count(); $i++) {
            $flags[$i] = RoundHistory::contiguous($rounds[$i - 1], $rounds[$i], $intervals);
        }

        $windows = 0;
        $hits = 0;

        for ($anchor = 0; $anchor + $horizon < $rounds->count(); $anchor++) {
            for ($j = $anchor + 1; $j <= $anchor + $horizon; $j++) {
                if (! $flags[$j]) {
                    continue 2;
                }
            }

            $windows++;
            $hits += TargetMatcher::evaluate($target, $rounds->slice($anchor + 1, $horizon)->values())['hit'] ? 1 : 0;
        }

        return ['rate' => $windows > 0 ? $hits / $windows : null, 'windows' => $windows, 'hits' => $hits];
    }

    /**
     * Rounds ending in [from, to) using binary search over sorted end times.
     *
     * @param  Collection<int, Round>  $rounds
     * @param  array<int, int>  $times
     * @return Collection<int, Round>
     */
    private function slice(Collection $rounds, array $times, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $lo = $this->lowerBound($times, $from->getTimestampMs());
        $hi = $this->lowerBound($times, $to->getTimestampMs());

        return $rounds->slice($lo, $hi - $lo)->values();
    }

    /**
     * @param  array<int, int>  $values
     */
    private function lowerBound(array $values, int $needle): int
    {
        $lo = 0;
        $hi = count($values);

        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);

            if ($values[$mid] < $needle) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }
}
