<?php

namespace App\Forecasting;

use App\Models\Round;
use App\Models\Stream;
use App\Support\Multiplier;

/**
 * Rule D observations: purple trains, blue streaks within a clock minute, exact 1.00x streaks and
 * colour proportions over a configurable lookback. Descriptive only; computed from past rounds.
 */
class ObservationService
{
    public function __construct(private CoverageService $coverage) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Stream $stream, int $lookback): array
    {
        $rounds = Round::query()
            ->where('stream_id', $stream->id)
            ->closedInOrder()
            ->reorder()
            ->orderByDesc('provider_ended_at')
            ->limit($lookback)
            ->get()
            ->reverse()
            ->values();

        $n = $rounds->count();
        $counts = $rounds->countBy(fn (Round $r) => $r->colour->value);
        $intervals = $rounds->isEmpty() ? collect() : $this->coverage->intervals($stream->id, $rounds->first()->provider_ended_at, $rounds->last()->provider_ended_at);

        $purpleRuns = [];
        $blueRuns = [];
        $oneXRuns = [];
        $blueInMinute = ['3' => 0, '4' => 0, '5' => 0, '6+' => 0];
        $run = null;
        $blueRun = [];
        $oneXRun = 0;

        foreach ($rounds as $i => $round) {
            $contiguous = $i === 0 || RoundHistory::contiguous($rounds[$i - 1], $round, $intervals);

            if (! $contiguous) {
                $this->closeRuns($run, $purpleRuns, $blueRun, $blueRuns, $blueInMinute, $oneXRun, $oneXRuns);
            }

            if ($round->colour->value === 'purple') {
                $run ??= ['length' => 0, 'highest' => '0.00', 'ended_at' => null];
                $run['length']++;
                $run['highest'] = bccomp((string) $round->final_multiplier, $run['highest'], 2) > 0 ? (string) $round->final_multiplier : $run['highest'];
                $run['ended_at'] = $round->provider_ended_at->toIso8601ZuluString('millisecond');
            } elseif ($run !== null) {
                $purpleRuns[] = $run;
                $run = null;
            }

            if ($round->colour->value === 'blue') {
                $blueRun[] = $round;
            } elseif ($blueRun !== []) {
                $this->recordBlueRun($blueRun, $blueRuns, $blueInMinute);
                $blueRun = [];
            }

            if (Multiplier::equals((string) $round->final_multiplier, '1.00')) {
                $oneXRun++;
            } elseif ($oneXRun > 0) {
                $oneXRuns[] = $oneXRun;
                $oneXRun = 0;
            }
        }

        $currentPurple = $run['length'] ?? 0;
        $currentBlue = count($blueRun);
        $this->closeRuns($run, $purpleRuns, $blueRun, $blueRuns, $blueInMinute, $oneXRun, $oneXRuns);

        return [
            'lookback_rounds' => $lookback,
            'rounds_observed' => $n,
            'colour_counts' => collect(['blue', 'purple', 'pink'])->mapWithKeys(fn ($c) => [$c => [
                'count' => $counts[$c] ?? 0,
                'proportion' => $n > 0 ? round(($counts[$c] ?? 0) / $n, 4) : null,
            ]])->all(),
            'current_purple_run' => $currentPurple,
            'current_blue_run' => $currentBlue,
            'purple_runs' => [
                'count' => count($purpleRuns),
                'length_distribution' => collect($purpleRuns)->countBy('length')->sortKeys()->all(),
                'recent' => array_slice(array_reverse($purpleRuns), 0, 10),
            ],
            'blue_runs_length_distribution' => collect($blueRuns)->countBy()->sortKeys()->all(),
            'blue_streaks_within_one_minute' => $blueInMinute,
            'exact_1x_runs_length_distribution' => collect($oneXRuns)->countBy()->sortKeys()->all(),
            'note' => 'Descriptive counts only. "Stable" conditions are not defined by the notes, so no stability threshold is applied.',
        ];
    }

    /**
     * @param  array<int, Round>  $blueRun
     * @param  array<int, int>  $blueRuns
     * @param  array<string, int>  $blueInMinute
     */
    private function recordBlueRun(array $blueRun, array &$blueRuns, array &$blueInMinute): void
    {
        $blueRuns[] = count($blueRun);

        foreach (collect($blueRun)->groupBy(fn (Round $r) => $r->provider_ended_at->format('Y-m-d H:i')) as $group) {
            $size = $group->count();

            if ($size >= 3) {
                $blueInMinute[$size >= 6 ? '6+' : (string) $size]++;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $run
     * @param  array<int, array<string, mixed>>  $purpleRuns
     * @param  array<int, Round>  $blueRun
     * @param  array<int, int>  $blueRuns
     * @param  array<string, int>  $blueInMinute
     * @param  array<int, int>  $oneXRuns
     */
    private function closeRuns(?array &$run, array &$purpleRuns, array &$blueRun, array &$blueRuns, array &$blueInMinute, int &$oneXRun, array &$oneXRuns): void
    {
        if ($run !== null) {
            $purpleRuns[] = $run;
            $run = null;
        }

        if ($blueRun !== []) {
            $this->recordBlueRun($blueRun, $blueRuns, $blueInMinute);
            $blueRun = [];
        }

        if ($oneXRun > 0) {
            $oneXRuns[] = $oneXRun;
            $oneXRun = 0;
        }
    }
}
