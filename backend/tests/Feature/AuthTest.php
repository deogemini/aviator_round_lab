<?php

namespace Tests\Feature;

use App\Enums\DataSource;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\LabTestCase;

class AuthTest extends LabTestCase
{
    /**
     * @return array<string, string>
     */
    private function registration(string $email = 'amina@example.test'): array
    {
        return [
            'name' => 'Amina',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'device_name' => 'Pixel test',
        ];
    }

    public function test_first_registered_user_becomes_admin_and_gets_a_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated();

        $response->assertJsonPath('user.is_admin', true)->assertJsonPath('token_type', 'Bearer');
        $this->assertNotEmpty($response->json('token'));
        $this->assertNotNull($response->json('expires_at'));

        $second = $this->postJson('/api/v1/auth/register', $this->registration('baraka@example.test'))->assertCreated();
        $second->assertJsonPath('user.is_admin', false);
    }

    public function test_registration_validation(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => '', 'email' => 'not-an-email', 'password' => 'short', 'password_confirmation' => 'other'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'password']);

        $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated();
        $this->postJson('/api/v1/auth/register', $this->registration('AMINA@Example.test'))
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'An account with this email already exists.');
    }

    public function test_closed_registration_still_allows_the_first_admin_only(): void
    {
        config(['lab.registration_open' => false]);

        $this->postJson('/api/v1/auth/register', $this->registration())->assertCreated()->assertJsonPath('user.is_admin', true);
        $this->postJson('/api/v1/auth/register', $this->registration('late@example.test'))->assertForbidden();
        $this->assertSame(1, User::query()->count());
    }

    public function test_password_is_hashed_and_never_returned(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->registration());

        $user = User::query()->sole();
        $this->assertNotSame('secret123', $user->password);
        $this->assertTrue(Hash::check('secret123', $user->password));
        $this->assertStringNotContainsString('password', json_encode($response->json('user')));
    }

    public function test_login_with_correct_and_wrong_credentials(): void
    {
        User::factory()->create(['email' => 'amina@example.test', 'password' => 'secret123']);

        $this->postJson('/api/v1/auth/login', ['email' => ' Amina@Example.test ', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'is_admin']]);

        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.test', 'password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'secret123'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
    }

    public function test_repeated_failed_logins_are_rate_limited(): void
    {
        RateLimiter::clear('amina@example.test|127.0.0.1');
        User::factory()->create(['email' => 'amina@example.test', 'password' => 'secret123']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.test', 'password' => 'wrong'])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.test', 'password' => 'secret123'])->assertStatus(429);
    }

    public function test_token_grants_access_and_logout_revokes_it(): void
    {
        $token = $this->postJson('/api/v1/auth/register', $this->registration())->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.email', 'amina@example.test');
        $this->withToken($token)->getJson('/api/v1/platforms')->assertOk();

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame(0, PersonalAccessToken::query()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $token = $this->postJson('/api/v1/auth/register', $this->registration())->json('token');

        $this->travel(config('sanctum.expiration') + 1)->minutes();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_lab_endpoints_require_authentication(): void
    {
        $stream = Stream::resolve('demo', 'demo-room-1', DataSource::Demo);

        foreach (['/api/v1/platforms', "/api/v1/streams/{$stream->id}/live", "/api/v1/streams/{$stream->id}/rounds", "/api/v1/streams/{$stream->id}/forecasts", "/api/v1/streams/{$stream->id}/performance", '/api/v1/rules', '/api/v1/settings', '/api/v1/auth/me'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $this->get('/api/v1/platforms')->assertUnauthorized();
        $this->putJson('/api/v1/settings', ['lookback_rounds' => 300])->assertUnauthorized();
    }

    public function test_only_admins_can_change_settings_rules_and_operator_connections(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/settings')->assertOk();
        $this->getJson('/api/v1/rules')->assertOk();
        $this->putJson('/api/v1/settings', ['lookback_rounds' => 300])->assertForbidden();
        $this->postJson('/api/v1/rules/C_BLUE_INDICATORS/versions', ['params' => config('lab.rules.C_BLUE_INDICATORS.params'), 'enabled' => true])->assertForbidden();
        $this->postJson('/api/v1/platforms/sportpesa/connect')->assertForbidden();
        $this->postJson('/api/v1/platforms/sportpesa/disconnect')->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->putJson('/api/v1/settings', ['lookback_rounds' => 300])->assertOk();
    }

    public function test_private_stream_channel_requires_a_signed_in_user(): void
    {
        config(['broadcasting.default' => 'reverb']);
        app(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');
        $stream = Stream::resolve('demo', 'demo-room-1', DataSource::Demo);
        $payload = ['socket_id' => '1234.5678', 'channel_name' => "private-lab.stream.{$stream->id}"];

        $this->postJson('/api/broadcasting/auth', $payload)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/broadcasting/auth', $payload)->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-lab.stream.999999'])->assertForbidden();
    }

    public function test_realtime_settings_use_the_public_websocket_address_not_the_internal_one(): void
    {
        Sanctum::actingAs(User::factory()->create());
        // Laravel publishes to Reverb internally over plain HTTP on 8080…
        config([
            'reverb.apps.apps.0.options.port' => 8080,
            'reverb.apps.apps.0.options.scheme' => 'http',
            'lab.realtime.public_port' => 443,
            'lab.realtime.public_scheme' => 'https',
        ]);

        // …while the app is told to connect through the web server with TLS.
        $this->getJson('/api/v1/settings')
            ->assertJsonPath('realtime.port', 443)
            ->assertJsonPath('realtime.scheme', 'wss');

        config(['lab.realtime.public_port' => null, 'lab.realtime.public_scheme' => null]);
        $this->getJson('/api/v1/settings')
            ->assertJsonPath('realtime.port', 8080)
            ->assertJsonPath('realtime.scheme', 'ws');
    }

    public function test_settings_expose_private_channel_details_but_no_secret(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/settings')->assertOk();
        $response->assertJsonPath('realtime.channel_pattern', 'private-lab.stream.{id}');
        $response->assertJsonPath('realtime.auth_endpoint', '/api/broadcasting/auth');
        $this->assertStringNotContainsString((string) config('reverb.apps.apps.0.secret'), $response->getContent());
    }
}
