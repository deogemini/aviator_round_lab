<?php

namespace App\Console\Commands;

use App\Feeds\DemoRoundGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Writes a deterministic replay CSV from the demo generator (useful for trying lab:replay).
 */
class ExportDemoHistory extends Command
{
    protected $signature = 'lab:export-demo-history
        {path : Output CSV path}
        {--rounds=2000}
        {--seed=}
        {--start=2026-01-01T00:00:00Z}';

    protected $description = 'Export seeded demo rounds as a replay CSV';

    public function handle(): int
    {
        $generator = new DemoRoundGenerator((int) ($this->option('seed') ?: config('lab.demo_seed')), 'export');
        $cursor = CarbonImmutable::parse((string) $this->option('start'))->utc();
        $handle = fopen((string) $this->argument('path'), 'w');
        fputcsv($handle, ['round_id', 'started_at', 'ended_at', 'multiplier'], escape: '\\');

        for ($i = 0; $i < (int) $this->option('rounds'); $i++) {
            $round = $generator->round($i);
            $start = $cursor->addMilliseconds(DemoRoundGenerator::BETTING_PHASE_MS);
            $end = $start->addMilliseconds($round['flight_ms']);
            fputcsv($handle, [$round['round_id'], $start->toIso8601ZuluString('millisecond'), $end->toIso8601ZuluString('millisecond'), $round['multiplier']], escape: '\\');
            $cursor = $end->addSecond();
        }

        fclose($handle);
        $this->info('Wrote '.$this->option('rounds').' rounds to '.$this->argument('path'));

        return self::SUCCESS;
    }
}
