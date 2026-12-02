<?php

namespace Tests\Feature;

use App\Enums\DataSource;
use App\Forecasting\RuleRegistry;
use App\Models\Forecast;
use App\Models\PlatformConnection;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Models\Stream;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\LabTestCase;

/**
 * Generic, config-driven live integration. No operator endpoints are hard-coded; these tests use
 * placeholder URLs supplied through configuration only.
 */
class LiveIntegrationTest extends LabTestCase
{
    private string $secret = 'test-ingest-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function enableSharedFeed(): void
    {
        config(['lab.platforms.sportpesa.mode' => 'shared_feed', 'lab.platforms.sportpesa.ingest_secret' => $this->secret]);
    }

    private function enableAccountLinked(): void
    {
        config([
            'lab.platforms.sportpesa.mode' => 'account_linked',
            'lab.platforms.sportpesa.ingest_secret' => $this->secret,
            'lab.platforms.sportpesa.oauth' => [
                'authorize_url' => 'https://operator.example.test/authorize',
                'token_url' => 'https://operator.example.test/token',
                'client_id' => 'client-123',
                'client_secret' => 'client-secret',
                'redirect_uri' => 'http://localhost:8000/api/v1/platforms/sportpesa/oauth/callback',
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function push(array $body, ?string $secret = null)
    {
        $json = json_encode($body);

        return $this->call('POST', '/api/v1/feeds/sportpesa/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LAB_SIGNATURE' => 'sha256='.hash_hmac('sha256', $json, $secret ?? $this->secret),
        ], $json);
    }

    public function test_configured_shared_feed_accepts_signed_events_and_rejects_bad_signatures(): void
    {
        $this->enableSharedFeed();
        $now = CarbonImmutable::now()->utc();

        $this->push(['type' => 'heartbeat', 'room' => 'table-7', 'provider_ts' => $now->toIso8601ZuluString('millisecond')], 'wrong')->assertStatus(401);

        $this->push(['events' => [
            ['type' => 'round_started', 'room' => 'table-7', 'round_id' => 'R1', 'provider_ts' => $now->subSeconds(4)->toIso8601ZuluString('millisecond')],
            ['type' => 'round_ended', 'room' => 'table-7', 'round_id' => 'R1', 'provider_ts' => $now->toIso8601ZuluString('millisecond'), 'multiplier' => '2.35'],
            ['type' => 'round_ended', 'room' => 'table-7', 'round_id' => 'R2', 'multiplier' => '0.5'],
        ]])->assertStatus(202)
            ->assertJsonPath('results.0.status', 'accepted')
            ->assertJsonPath('results.2.status', 'rejected');

        $round = Round::query()->where('external_round_id', 'R1')->sole();
        $this->assertSame(4000, $round->duration_ms);
        $this->assertSame('live', $round->stream->source->value);
    }

    public function test_live_label_requires_fresh_events_for_that_room(): void
    {
        $this->enableSharedFeed();
        $this->getJson('/api/v1/platforms')->assertJsonFragment(['availability_label' => 'Integration configured']);

        $now = CarbonImmutable::now()->utc();
        $this->push(['type' => 'heartbeat', 'room' => 'table-7', 'provider_ts' => $now->toIso8601ZuluString('millisecond')])->assertStatus(202);
        $stream = Stream::query()->where('room_key', 'table-7')->sole();

        $this->getJson("/api/v1/streams/{$stream->id}/live")->assertJsonPath('status.code', 'live')->assertJsonPath('status.is_live', true);

        $other = Stream::resolve('sportpesa', 'table-8', DataSource::Live);
        $this->getJson("/api/v1/streams/{$other->id}/live")->assertJsonPath('status.is_live', false)->assertJsonPath('status.code', 'waiting');

        $this->travel(config('lab.feed_stale_seconds') + 5)->seconds();
        $this->getJson("/api/v1/streams/{$stream->id}/live")->assertJsonPath('status.is_live', false)->assertJsonPath('status.code', 'stale');
    }

    public function test_status_becomes_unavailable_when_integration_is_removed(): void
    {
        $this->enableSharedFeed();
        $this->push(['type' => 'heartbeat', 'room' => 'table-7', 'provider_ts' => CarbonImmutable::now()->toIso8601ZuluString('millisecond')]);
        $stream = Stream::query()->where('room_key', 'table-7')->sole();

        config(['lab.platforms.sportpesa.mode' => null]);
        $this->getJson("/api/v1/streams/{$stream->id}/live")->assertJsonPath('status.code', 'unavailable');
    }

    public function test_account_linked_flow_stores_encrypted_tokens_and_is_not_live_without_events(): void
    {
        $this->enableAccountLinked();
        Http::fake(['https://operator.example.test/token' => Http::response(['access_token' => 'AT-123', 'refresh_token' => 'RT-456', 'expires_in' => 3600])]);

        $connect = $this->postJson('/api/v1/platforms/sportpesa/connect')->assertOk();
        parse_str(parse_url($connect->json('authorize_url'), PHP_URL_QUERY), $query);
        $this->assertSame('client-123', $query['client_id']);
        $this->assertStringNotContainsString('client-secret', $connect->getContent());

        $this->get('/api/v1/platforms/sportpesa/oauth/callback?code=abc&state=wrong')->assertStatus(400);
        $this->get('/api/v1/platforms/sportpesa/oauth/callback?code=abc&state='.$query['state'])->assertOk();

        $connection = PlatformConnection::query()->sole();
        $this->assertSame('authorized', $connection->status);
        $this->assertSame('AT-123', $connection->access_token);
        $raw = DB::table('platform_connections')->first();
        $this->assertStringNotContainsString('AT-123', $raw->access_token);
        $this->assertStringNotContainsString('RT-456', $raw->refresh_token);
        $this->assertStringNotContainsString('AT-123', json_encode($connection->toArray()));

        Http::assertSent(fn ($request) => $request['grant_type'] === 'authorization_code' && $request['code'] === 'abc');

        $platform = collect($this->getJson('/api/v1/platforms')->json('data'))->firstWhere('key', 'sportpesa');
        $this->assertSame('authorized', $platform['connection_status']);

        $stream = Stream::resolve('sportpesa', 'table-1', DataSource::Live);
        $this->getJson("/api/v1/streams/{$stream->id}/live")
            ->assertJsonPath('status.code', 'authorized_waiting')
            ->assertJsonPath('status.is_live', false);

        $this->postJson('/api/v1/platforms/sportpesa/disconnect')->assertOk();
        $this->assertNull(PlatformConnection::query()->sole()->access_token);
    }

    public function test_failed_token_exchange_does_not_authorize(): void
    {
        $this->enableAccountLinked();
        Http::fake(['https://operator.example.test/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $connect = $this->postJson('/api/v1/platforms/sportpesa/connect');
        parse_str(parse_url($connect->json('authorize_url'), PHP_URL_QUERY), $query);

        $this->get('/api/v1/platforms/sportpesa/oauth/callback?code=abc&state='.$query['state'])->assertStatus(502);
        $this->assertSame('failed', PlatformConnection::query()->sole()->status);
    }

    public function test_pushed_events_create_rule_versions_on_first_use(): void
    {
        RuleVersion::query()->delete();
        app(RuleRegistry::class)->forgetCachedVersions();
        $this->enableSharedFeed();
        $now = CarbonImmutable::now()->utc();

        $this->push(['type' => 'round_ended', 'room' => 'table-7', 'round_id' => 'P1', 'provider_ts' => $now->toIso8601ZuluString('millisecond'), 'multiplier' => '15.00'])->assertStatus(202);

        $this->assertTrue(RuleVersion::query()->exists());
        $this->assertSame(1, Forecast::query()->where('rule_code', 'A_PINK')->where('mode', 'live')->count());
    }

    public function test_shared_feed_mode_does_not_offer_sign_in(): void
    {
        $this->enableSharedFeed();
        $this->postJson('/api/v1/platforms/sportpesa/connect')->assertStatus(409)->assertJsonFragment(['message' => 'This platform uses a shared feed. Select a room; no sign-in is required.']);
    }
}
