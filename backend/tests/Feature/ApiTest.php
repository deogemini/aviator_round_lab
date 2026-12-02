<?php

namespace Tests\Feature;

use App\Enums\DataSource;
use App\Models\RuleVersion;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\LabTestCase;

class ApiTest extends LabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    public function test_platform_list_shows_demo_and_sportpesa_unavailable(): void
    {
        $response = $this->getJson('/api/v1/platforms')->assertOk();

        $sportpesa = collect($response->json('data'))->firstWhere('key', 'sportpesa');
        $this->assertSame('Integration unavailable', $sportpesa['availability_label']);
        $this->assertFalse($sportpesa['available']);
        $this->assertSame([], $sportpesa['rooms']);
        $this->assertNotEmpty($sportpesa['unavailable_reason']);

        $demo = collect($response->json('data'))->firstWhere('key', 'demo');
        $this->assertTrue($demo['available']);
        $this->assertCount(2, $demo['rooms']);
    }

    public function test_unavailable_sportpesa_refuses_connect_and_ingest(): void
    {
        $this->postJson('/api/v1/platforms/sportpesa/connect')->assertStatus(409);
        $this->postJson('/api/v1/feeds/sportpesa/events', ['type' => 'heartbeat'])->assertNotFound();
    }

    public function test_live_endpoint_for_demo_never_reports_live(): void
    {
        $this->source = DataSource::Demo;
        $this->room = 'demo-room-1';
        $this->round('d1', now()->subSeconds(5)->toIso8601ZuluString(), 2, '2.00');
        $stream = $this->stream();

        $response = $this->getJson("/api/v1/streams/{$stream->id}/live")->assertOk();
        $this->assertSame('demo_receiving', $response->json('status.code'));
        $this->assertFalse($response->json('status.is_live'));
        $this->assertSame('Purple', $response->json('last_closed_round.colour_label'));
        $this->assertSame('2.00', $response->json('last_closed_round.final_multiplier'));
    }

    public function test_rounds_filters(): void
    {
        $this->sequenceOfRounds('f', '2026-03-09T10:00:00Z', ['1.50', '2.50', '15.00', '30.00']);
        $id = $this->stream()->id;

        $this->assertCount(2, $this->getJson("/api/v1/streams/{$id}/rounds?colour=pink")->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson("/api/v1/streams/{$id}/rounds?min_multiplier=20")->json('data'));
        $this->assertCount(2, $this->getJson("/api/v1/streams/{$id}/rounds?max_multiplier=2.50")->json('data'));
        $this->assertCount(1, $this->getJson("/api/v1/streams/{$id}/rounds?from=2026-03-09T10:00:15Z&to=2026-03-09T10:00:25Z")->json('data'));
        $this->getJson("/api/v1/streams/{$id}/rounds?colour=green")->assertStatus(422)->assertJsonValidationErrors('colour');
    }

    public function test_forecast_list_and_detail_expose_target_window_and_triggers(): void
    {
        $this->heartbeats('2026-03-09T10:00:00Z', '2026-03-09T10:00:20Z');
        $this->ending('p', '2026-03-09T10:00:15Z', '12.00');
        $stream = $this->stream();

        $list = $this->getJson("/api/v1/streams/{$stream->id}/forecasts?state=pending")->assertOk();
        $item = collect($list->json('data'))->firstWhere('rule_code', 'A_PINK');
        $this->assertSame('2026-03-09T10:03:00.000Z', $item['window_starts_at']);
        $this->assertSame('pending', $item['state']);
        $this->assertNotEmpty($item['rule']['window']);

        $detail = $this->getJson("/api/v1/forecasts/{$item['id']}")->assertOk();
        $this->assertSame('12.00', $detail->json('triggers.0.multiplier'));
        $this->getJson("/api/v1/streams/{$stream->id}/forecasts?state=won")->assertStatus(422);
    }

    public function test_performance_report_lists_every_rule_and_indicator_variant(): void
    {
        $this->sequenceOfRounds('f', '2026-03-09T10:00:00Z', ['1.43', '2.50', '15.00', '1.30', '1.20', '1.10']);
        $stream = $this->stream();

        $report = $this->getJson("/api/v1/streams/{$stream->id}/performance")->assertOk();
        $codes = collect($report->json('rules'))->pluck('code');

        foreach (array_keys(config('lab.rules')) as $code) {
            $this->assertContains($code, $codes);
        }

        $c = collect($report->json('rules'))->firstWhere('code', 'C_BLUE_INDICATORS');
        $this->assertCount(9, $c['variants'], 'All triggers + every one of the 8 indicator values, including untriggered ones');
        $this->assertArrayHasKey('difference_pp', $c['variants'][0]);
        $this->assertArrayHasKey('baseline_rate', $c['variants'][0]);
        $this->assertSame('Historical replay statistics (not issued live)', $report->json('source_label'));
        $this->assertNotNull($report->json('simulation'));
        $this->assertSame('Estimated time of next event above 7x', $report->json('event_timing.label'));
    }

    public function test_settings_update_and_validation(): void
    {
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('display_timezone', 'Africa/Dar_es_Salaam');
        $this->putJson('/api/v1/settings', ['lookback_rounds' => 300, 'display_timezone' => 'UTC'])->assertOk()->assertJsonPath('lookback_rounds', 300);
        $this->putJson('/api/v1/settings', ['lookback_rounds' => 5])->assertStatus(422)->assertJsonValidationErrors('lookback_rounds');
        $this->putJson('/api/v1/settings', ['display_timezone' => 'Mars/Base'])->assertStatus(422);
    }

    public function test_rule_versions_are_created_through_api_with_full_params(): void
    {
        $this->getJson('/api/v1/rules')->assertOk()->assertJsonFragment(['code' => 'S4_PPB_5X', 'enabled' => false]);

        $params = config('lab.rules.C_BLUE_INDICATORS.params');
        $params['horizon_rounds'] = 8;

        $this->postJson('/api/v1/rules/C_BLUE_INDICATORS/versions', ['params' => $params, 'enabled' => true, 'notes' => 'N=8'])
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->assertNotNull(RuleVersion::query()->where('rule_code', 'C_BLUE_INDICATORS')->where('version', 1)->value('effective_until'));

        $this->postJson('/api/v1/rules/C_BLUE_INDICATORS/versions', ['params' => ['horizon_rounds' => 3], 'enabled' => true])->assertStatus(422);
        $this->postJson('/api/v1/rules/S7_ONE_X_STREAK/versions', ['params' => config('lab.rules.S7_ONE_X_STREAK.params'), 'enabled' => true])->assertStatus(422);
        $this->postJson('/api/v1/rules/NOPE/versions', ['params' => ['x' => 1], 'enabled' => true])->assertNotFound();
    }

    public function test_observations_report_runs_and_exact_one_x_streaks(): void
    {
        $this->sequenceOfRounds('f', '2026-03-09T10:00:00Z', ['1.50', '2.50', '3.50', '4.00', '1.00', '1.00', '1.20', '12.00']);
        $stream = $this->stream();

        $obs = $this->getJson("/api/v1/streams/{$stream->id}/observations?lookback=50")->assertOk();
        $this->assertSame(['3' => 1], $obs->json('purple_runs.length_distribution'));
        $this->assertSame(['2' => 1], $obs->json('exact_1x_runs_length_distribution'));
        $this->assertSame(['1' => 1, '3' => 1], $obs->json('blue_runs_length_distribution'));
        $this->assertSame(8, $obs->json('rounds_observed'));
        $this->assertSame(0, $obs->json('blue_streaks_within_one_minute.3'), 'The three blues end across two clock minutes');
        $this->assertSame(0.5, $obs->json('colour_counts.blue.proportion'));
    }

    public function test_blue_streak_within_one_clock_minute_is_counted(): void
    {
        $this->sequenceOfRounds('f', '2026-03-09T10:00:00Z', ['2.50', '1.10', '1.20', '1.30', '2.10']);
        $stream = $this->stream();

        $this->getJson("/api/v1/streams/{$stream->id}/observations")->assertJsonPath('blue_streaks_within_one_minute.3', 1);
    }

    public function test_api_responses_never_include_secrets(): void
    {
        config(['lab.platforms.sportpesa.mode' => 'shared_feed', 'lab.platforms.sportpesa.ingest_secret' => 'super-secret-value']);

        $this->assertStringNotContainsString('super-secret-value', $this->getJson('/api/v1/platforms')->getContent());
        $this->assertStringNotContainsString('super-secret-value', $this->getJson('/api/v1/settings')->getContent());
    }
}
