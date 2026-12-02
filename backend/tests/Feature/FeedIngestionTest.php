<?php

namespace Tests\Feature;

use App\Enums\FeedEventType;
use App\Feeds\FeedEventProcessor;
use App\Jobs\ProcessFeedEvent;
use App\Models\FeedEvent;
use App\Models\Forecast;
use App\Models\ForecastTrigger;
use App\Models\NextRoundEstimate;
use App\Models\Round;
use App\Models\Stream;
use Tests\LabTestCase;

class FeedIngestionTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
    }

    public function test_duration_comes_from_provider_timestamps_and_arrival_times_are_stored_separately(): void
    {
        $this->send(FeedEventType::RoundStarted, 'r1', '2026-03-01T09:00:00.000Z', receivedAt: '2026-03-01T09:00:00.400Z', sequence: 1);
        $this->send(FeedEventType::RoundEnded, 'r1', '2026-03-01T09:00:07.250Z', '3.10', receivedAt: '2026-03-01T09:00:08.900Z', sequence: 1);

        $round = $this->roundModel('r1');

        $this->assertSame(7250, $round->duration_ms);
        $this->assertSame('2026-03-01T09:00:00.000Z', $round->provider_started_at->toIso8601ZuluString('millisecond'));
        $this->assertSame('2026-03-01T09:00:00.400Z', $round->received_started_at->toIso8601ZuluString('millisecond'));
        $this->assertSame('2026-03-01T09:00:08.900Z', $round->received_ended_at->toIso8601ZuluString('millisecond'));
        $this->assertSame('purple', $round->colour->value);
        $this->assertSame('3.10', (string) $round->final_multiplier);
    }

    public function test_round_with_only_a_final_multiplier_has_no_duration(): void
    {
        $round = $this->ending('only-end', '2026-03-01T09:00:07Z', '1.50');

        $this->assertNull($round->duration_ms);
        $this->assertSame(Round::STATE_CLOSED, $round->state);
    }

    public function test_duplicate_events_are_ignored(): void
    {
        $first = $this->send(FeedEventType::RoundEnded, 'dup', '2026-03-01T09:00:07Z', '10.00');
        $second = $this->send(FeedEventType::RoundEnded, 'dup', '2026-03-01T09:00:07Z', '10.00');
        $byId = $this->send(FeedEventType::RoundEnded, 'dup2', '2026-03-01T09:00:09Z', '12.00', eventId: 'abc');
        $byIdAgain = $this->send(FeedEventType::RoundEnded, 'dup2', '2026-03-01T09:00:09.500Z', '12.00', eventId: 'abc');

        $this->assertSame('accepted', $first['status']);
        $this->assertSame('duplicate', $second['status']);
        $this->assertSame('accepted', $byId['status']);
        $this->assertSame('duplicate', $byIdAgain['status']);
        $this->assertSame(2, FeedEvent::query()->count());
        $this->assertSame(1, Forecast::query()->where('rule_code', 'A_PINK')->count(), 'Both pinks target the same minute');
    }

    public function test_a_conflicting_final_multiplier_is_rejected_not_overwritten(): void
    {
        $this->ending('c1', '2026-03-01T09:00:07Z', '2.50');
        $this->send(FeedEventType::RoundEnded, 'c1', '2026-03-01T09:00:07.100Z', '25.00');

        $this->assertSame('2.50', (string) $this->roundModel('c1')->final_multiplier);
        $this->assertSame('conflicting_final_multiplier', FeedEvent::query()->latest('id')->value('rejected_reason'));
    }

    public function test_round_ids_reused_in_different_rooms_stay_separate(): void
    {
        $this->round('42', '2026-03-01T09:00:00Z', 3, '1.20', room: 'room-a');
        $this->round('42', '2026-03-01T09:00:01Z', 9, '15.00', room: 'room-b');

        $this->assertSame(2, Stream::query()->count());
        $this->assertSame('1.20', (string) $this->roundModel('42', 'room-a')->final_multiplier);
        $this->assertSame('15.00', (string) $this->roundModel('42', 'room-b')->final_multiplier);
        $this->assertSame(0, Forecast::query()->where('stream_id', $this->stream('room-a')->id)->where('rule_code', 'A_PINK')->count());
        $this->assertSame(1, Forecast::query()->where('stream_id', $this->stream('room-b')->id)->where('rule_code', 'A_PINK')->count());
    }

    public function test_out_of_order_start_after_end_still_yields_duration(): void
    {
        $this->send(FeedEventType::RoundEnded, 'late-start', '2026-03-01T09:00:10Z', '2.00');
        $this->send(FeedEventType::RoundStarted, 'late-start', '2026-03-01T09:00:04Z', receivedAt: '2026-03-01T09:00:11Z');

        $round = $this->roundModel('late-start');
        $this->assertSame(6000, $round->duration_ms);
        $this->assertSame(Round::STATE_CLOSED, $round->state);
    }

    public function test_ticks_update_current_multiplier_but_never_reopen_a_closed_round(): void
    {
        $this->send(FeedEventType::RoundStarted, 't1', '2026-03-01T09:00:00Z');
        $this->send(FeedEventType::RoundTick, 't1', '2026-03-01T09:00:02Z', '1.13');
        $this->assertSame('1.13', (string) $this->roundModel('t1')->current_multiplier);

        $this->send(FeedEventType::RoundTick, 't1', '2026-03-01T09:00:01Z', '1.06');
        $this->assertSame('1.13', (string) $this->roundModel('t1')->current_multiplier, 'Older tick ignored');

        $this->send(FeedEventType::RoundEnded, 't1', '2026-03-01T09:00:03Z', '1.20');
        $this->send(FeedEventType::RoundTick, 't1', '2026-03-01T09:00:04Z', '1.27');

        $round = $this->roundModel('t1');
        $this->assertSame(Round::STATE_CLOSED, $round->state);
        $this->assertSame('1.20', (string) $round->current_multiplier);
    }

    public function test_reprocessing_a_job_retry_creates_nothing_new(): void
    {
        $this->ending('p1', '2026-03-01T09:00:07Z', '12.00');
        $forecasts = Forecast::query()->count();
        $eventId = FeedEvent::query()->latest('id')->value('id');

        (new ProcessFeedEvent($eventId))->handle(app(FeedEventProcessor::class));
        FeedEvent::query()->whereKey($eventId)->update(['processed_at' => null]);
        (new ProcessFeedEvent($eventId))->handle(app(FeedEventProcessor::class));

        $this->assertSame($forecasts, Forecast::query()->count());
        $this->assertSame(1, ForecastTrigger::query()->where('round_id', $this->roundModel('p1')->id)->count());
        $this->assertSame(1, NextRoundEstimate::query()->count());
    }

    public function test_invalid_events_are_refused_at_the_boundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->send(FeedEventType::RoundEnded, 'bad', '2026-03-01T09:00:07Z', '0.95');
    }
}
