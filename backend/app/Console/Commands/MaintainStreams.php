<?php

namespace App\Console\Commands;

use App\Enums\DataSource;
use App\Forecasting\ForecastScorer;
use App\Forecasting\RuleRegistry;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Wall-clock housekeeping for demo/live streams: forecasts whose window can no longer be verified
 * because the feed went silent become Unscored (never Miss).
 */
class MaintainStreams extends Command
{
    protected $signature = 'lab:maintain';

    protected $description = 'Mark forecasts unscored when a demo/live feed has gone silent';

    public function handle(ForecastScorer $scorer, RuleRegistry $rules): int
    {
        $rules->ensureDefaults();
        $now = CarbonImmutable::now();

        Stream::query()->where('source', '!=', DataSource::Replay->value)->each(function (Stream $stream) use ($scorer, $now) {
            $scorer->scoreDue($stream, $now);
        });

        return self::SUCCESS;
    }
}
