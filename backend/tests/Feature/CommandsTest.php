<?php

namespace Tests\Feature;

use App\Enums\DataSource;
use App\Enums\ForecastState;
use App\Feeds\DemoRoundGenerator;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\Stream;
use Tests\LabTestCase;

class CommandsTest extends LabTestCase
{
    public function test_demo_feed_command_streams_seeded_rounds_and_resumes(): void
    {
        $this->artisan('lab:demo-feed', ['--room' => 'demo-room-2', '--seed' => 5, '--rounds' => 2, '--speed' => 40])->assertSuccessful();

        $stream = Stream::query()->where('room_key', 'demo-room-2')->sole();
        $this->assertSame(DataSource::Demo, $stream->source);
        $rounds = Round::query()->where('stream_id', $stream->id)->orderBy('provider_sequence')->get();
        $generator = new DemoRoundGenerator(5, 'demo-room-2');

        $this->assertCount(2, $rounds);
        $this->assertSame($generator->round(0)['multiplier'], (string) $rounds[0]->final_multiplier);
        $this->assertSame($generator->round(1)['multiplier'], (string) $rounds[1]->final_multiplier);
        $this->assertNotNull($rounds[0]->duration_ms);

        $this->artisan('lab:demo-feed', ['--room' => 'demo-room-2', '--seed' => 5, '--rounds' => 1, '--speed' => 40])->assertSuccessful();
        $this->assertSame($generator->round(2)['multiplier'], (string) Round::query()->where('stream_id', $stream->id)->orderByDesc('provider_sequence')->value('final_multiplier'));
    }

    public function test_unknown_demo_room_fails(): void
    {
        $this->artisan('lab:demo-feed', ['--room' => 'nope', '--rounds' => 1])->assertFailed();
    }

    public function test_replay_is_labelled_and_idempotent(): void
    {
        $path = storage_path('framework/testing-replay.csv');
        @mkdir(dirname($path), 0777, true);
        $this->artisan('lab:export-demo-history', ['path' => $path, '--rounds' => 30])->assertSuccessful();

        $this->artisan('lab:replay', ['file' => $path, '--room' => 'r1'])->assertSuccessful();
        $this->artisan('lab:replay', ['file' => $path, '--room' => 'r1'])->expectsOutputToContain('0 events accepted')->assertSuccessful();

        $stream = Stream::query()->where('room_key', 'r1')->sole();
        $this->assertSame(DataSource::Replay, $stream->source);
        $this->assertSame(30, Round::query()->where('stream_id', $stream->id)->count());
        $this->assertSame(0, Forecast::query()->where('mode', '!=', 'replay')->count());
        $this->assertGreaterThan(0, Forecast::query()->where('state', '!=', ForecastState::Pending->value)->count());

        @unlink($path);
    }

    public function test_maintain_marks_silent_demo_windows_unscored_without_touching_replay(): void
    {
        $this->bootRules(['A_PINK']);
        $this->source = DataSource::Demo;
        $this->room = 'demo-room-1';
        $this->heartbeats('2026-03-10T10:00:00Z', '2026-03-10T10:00:20Z');
        $this->ending('p', '2026-03-10T10:00:15Z', '12.00');

        $this->travelTo($this->at('2026-03-10T10:30:00Z'));
        $this->artisan('lab:maintain')->assertSuccessful();

        $forecast = Forecast::query()->where('rule_code', 'A_PINK')->sole();
        $this->assertSame(ForecastState::Unscored, $forecast->state);
    }

    public function test_calibration_freezes_a_new_version_from_earlier_data(): void
    {
        $this->bootRules(['C_BLUE_INDICATORS']);
        $this->sequenceOfRounds('c', '2026-03-10T10:00:00Z', ['1.43', '1.20', '55.00', '1.20', '1.30', '1.40', '1.13', '1.50', '1.60', '1.70', '1.80', '1.90']);
        $stream = $this->stream();

        $this->artisan('lab:calibrate-rule-c', ['stream' => $stream->id, '--candidates' => '2,5', '--until' => '2026-03-10T10:05:00Z', '--apply' => true])
            ->expectsOutputToContain('Frozen as rule version 2')
            ->assertSuccessful();
    }
}
