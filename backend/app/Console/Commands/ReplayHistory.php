<?php

namespace App\Console\Commands;

use App\Enums\DataSource;
use App\Feeds\FeedIngestor;
use App\Feeds\ReplayFeed;
use App\Forecasting\RuleRegistry;
use App\Models\Stream;
use Illuminate\Console\Command;

/**
 * Replays historical completed rounds through the same pipeline. Everything it produces is
 * labelled "replay" and is kept apart from demo and live statistics.
 */
class ReplayHistory extends Command
{
    protected $signature = 'lab:replay
        {file : CSV with columns round_id, started_at, ended_at, multiplier}
        {--platform=demo : Platform key the history belongs to}
        {--room=replay-room-1 : Room key}
        {--coverage-gap=120 : Seconds between consecutive events treated as a feed gap for this file}';

    protected $description = 'Replay historical rounds chronologically (labelled as replay, not live)';

    public function handle(FeedIngestor $ingestor, RuleRegistry $rules): int
    {
        $path = (string) $this->argument('file');

        if (! is_file($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $rules->ensureDefaults();
        $platform = (string) $this->option('platform');
        $room = (string) $this->option('room');
        $stream = Stream::resolve($platform, $room, DataSource::Replay, "{$room} (replay)");
        $stream->update(['coverage_gap_seconds' => (int) $this->option('coverage-gap')]);

        $counts = ['accepted' => 0, 'duplicate' => 0];
        $bar = $this->output->createProgressBar();

        foreach ((new ReplayFeed($path, $platform, $room))->events() as $event) {
            $result = $ingestor->ingest($event, sync: true);
            $counts[$result['status']]++;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Replay finished for stream #{$stream->id}: {$counts['accepted']} events accepted, {$counts['duplicate']} duplicates ignored.");

        return self::SUCCESS;
    }
}
