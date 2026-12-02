<?php

namespace App\Console\Commands;

use App\Enums\DataSource;
use App\Feeds\DemoFeed;
use App\Feeds\DemoRoundGenerator;
use App\Feeds\FeedIngestor;
use App\Feeds\NormalizedFeedEvent;
use App\Forecasting\RuleRegistry;
use App\Models\Round;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Runs the seeded demo generator in real time. Outcomes depend only on (seed, room, round index)
 * and never on the prediction rules. Restarting resumes at the next round index.
 */
class RunDemoFeed extends Command
{
    protected $signature = 'lab:demo-feed
        {--room=demo-room-1 : Demo room key}
        {--seed= : Override LAB_DEMO_SEED}
        {--rounds= : Stop after this many rounds}
        {--speed=1 : Time multiplier (2 = twice as fast; provider timestamps stay on the real clock)}
        {--drop-every=0 : Simulate a 40 s feed outage after every N rounds (0 = never)}';

    protected $description = 'Stream seeded demo rounds into the lab pipeline (demo data, never live)';

    public function handle(FeedIngestor $ingestor, RuleRegistry $rules): int
    {
        $room = (string) $this->option('room');
        $label = config("lab.platforms.demo.rooms.{$room}");

        if ($label === null) {
            $this->error("Unknown demo room [{$room}]. Configure it in config/lab.php.");

            return self::FAILURE;
        }

        $rules->ensureDefaults();
        $seed = (int) ($this->option('seed') ?: config('lab.demo_seed'));
        $speed = max(0.1, (float) $this->option('speed'));
        $dropEvery = (int) $this->option('drop-every');
        $stream = Stream::resolve('demo', $room, DataSource::Demo, $label);
        $startIndex = $this->nextIndex($stream);
        $roundLimit = $this->option('rounds') !== null ? (int) $this->option('rounds') : null;

        $this->info("Demo feed: room {$room}, seed {$seed}, starting at round index {$startIndex}. Ctrl+C to stop.");

        $clockStart = CarbonImmutable::now();
        $feed = new DemoFeed(new DemoRoundGenerator($seed, $room), $room, $startIndex, $clockStart, $roundLimit);
        $offsetMs = 0;
        $roundsDone = 0;

        foreach ($feed->events() as $event) {
            $scheduledMs = $clockStart->diffInMilliseconds($event->providerAt, true) / $speed + $offsetMs;
            $waitMs = $scheduledMs - $clockStart->diffInMilliseconds(CarbonImmutable::now(), true);

            if ($waitMs > 0) {
                usleep((int) ($waitMs * 1000));
            }

            $ingestor->ingest(new NormalizedFeedEvent(
                type: $event->type,
                platformKey: $event->platformKey,
                roomKey: $event->roomKey,
                source: DataSource::Demo,
                externalRoundId: $event->externalRoundId,
                providerAt: $clockStart->addMilliseconds((int) round($scheduledMs)),
                multiplier: $event->multiplier,
                sequence: $event->sequence,
                roomLabel: $label,
            ));

            if ($event->type->value === 'round_ended') {
                $roundsDone++;
                $stream->update(['demo_next_index' => $startIndex + $roundsDone]);
                $this->line(sprintf('%s  %sx', $event->externalRoundId, $event->multiplier));

                if ($dropEvery > 0 && $roundsDone % $dropEvery === 0) {
                    $this->warn('Simulating a 40 second feed outage (affected windows will be unscored).');
                    $offsetMs += 40000;
                }
            }
        }

        return self::SUCCESS;
    }

    private function nextIndex(Stream $stream): int
    {
        $last = Round::query()->where('stream_id', $stream->id)->max('provider_sequence');

        return max($stream->demo_next_index, $last !== null ? (int) $last + 1 : 0);
    }
}
