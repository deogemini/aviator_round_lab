<?php

namespace App\Console\Commands;

use App\Forecasting\BaselineCalculator;
use App\Forecasting\RoundHistory;
use App\Forecasting\RuleRegistry;
use App\Forecasting\TargetMatcher;
use App\Models\Round;
use App\Models\Stream;
use App\Support\Multiplier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Chronological calibration for Rule C's horizon N: choose N on rounds before --until (calibration
 * data only), then freeze it as a new rule version effective from --until. Rounds after that point
 * are untouched by the choice and are where the frozen version is evaluated.
 */
class CalibrateHorizon extends Command
{
    protected $signature = 'lab:calibrate-rule-c
        {stream : Stream id providing calibration rounds}
        {--candidates=3,5,10 : Candidate N values}
        {--until= : End of the calibration period (default: now)}
        {--apply : Save the chosen N as a new frozen rule version}';

    protected $description = 'Choose Rule C horizon on earlier data, then freeze it for later evaluation';

    public function handle(RuleRegistry $registry, BaselineCalculator $baselines): int
    {
        $registry->ensureDefaults();
        $stream = Stream::query()->findOrFail((int) $this->argument('stream'));
        $until = $this->option('until') ? CarbonImmutable::parse($this->option('until'))->utc() : CarbonImmutable::now();
        $version = $registry->current('C_BLUE_INDICATORS');
        $params = $version->params;
        $target = ['type' => 'at_least', 'value' => $params['target_min_multiplier']];

        $rounds = Round::query()->where('stream_id', $stream->id)->closedInOrder()->where('provider_ended_at', '<', $until)->get();

        if ($rounds->isEmpty()) {
            $this->error('No calibration rounds before the cut-off.');

            return self::FAILURE;
        }

        $from = $rounds->first()->provider_ended_at;
        $rows = [];

        foreach (array_map('intval', explode(',', (string) $this->option('candidates'))) as $n) {
            $hits = 0;
            $total = 0;

            foreach ($rounds as $index => $round) {
                if (! Multiplier::in((string) $round->final_multiplier, $params['trigger_multipliers']) || $index + $n >= $rounds->count()) {
                    continue;
                }

                $window = $rounds->slice($index + 1, $n)->values();
                $history = RoundHistory::upTo($window->last(), $window->last()->received_ended_at, $n + 1);

                if ($history->contiguousTail()->count() < $n + 1) {
                    continue;
                }

                $total++;
                $hits += TargetMatcher::evaluate($target, $window)['hit'] ? 1 : 0;
            }

            $baseline = $baselines->roundWindows($stream->id, $from, $until, $n, $target);
            $rate = $total ? $hits / $total : null;
            $rows[] = ['n' => $n, 'triggers' => $total, 'hit_rate' => $rate, 'baseline' => $baseline['rate'], 'lift_pp' => ($rate !== null && $baseline['rate'] !== null) ? ($rate - $baseline['rate']) * 100 : null];
        }

        $this->table(['N', 'Calibration triggers', 'Hit rate', 'Baseline', 'Difference (pp)'], array_map(fn ($r) => [
            $r['n'], $r['triggers'],
            $r['hit_rate'] !== null ? number_format($r['hit_rate'] * 100, 1).'%' : '—',
            $r['baseline'] !== null ? number_format($r['baseline'] * 100, 1).'%' : '—',
            $r['lift_pp'] !== null ? number_format($r['lift_pp'], 1) : '—',
        ], $rows));

        $best = collect($rows)->filter(fn ($r) => $r['lift_pp'] !== null)->sortByDesc('lift_pp')->first();

        if ($best === null) {
            $this->warn('Insufficient calibration data; nothing frozen.');

            return self::SUCCESS;
        }

        $this->info("Chosen on calibration data: N = {$best['n']}. This choice says nothing about later performance.");

        if ($this->option('apply')) {
            $new = $registry->createVersion('C_BLUE_INDICATORS', ['horizon_rounds' => $best['n']] + $params, true, "N={$best['n']} chosen on stream {$stream->id} data before {$until->toIso8601ZuluString()}", $until->max(CarbonImmutable::now()));
            $this->info("Frozen as rule version {$new->version}, effective from {$new->effective_from->toIso8601ZuluString()}.");
        }

        return self::SUCCESS;
    }
}
