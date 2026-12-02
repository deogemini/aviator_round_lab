<?php

namespace App\Http\Controllers\Api;

use App\Feeds\PlatformRegistry;
use App\Http\Controllers\Controller;
use App\Models\PlatformConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Platform list and the generic account-linked authorization flow. Only operator-documented URLs
 * from server configuration are used. Passwords and OTPs are entered on the operator's page in the
 * system browser; this app only receives an authorization code and keeps tokens on the server.
 */
class PlatformController extends Controller
{
    public function index(PlatformRegistry $registry): JsonResponse
    {
        return response()->json(['data' => $registry->describeAll()]);
    }

    public function connect(string $platform, PlatformRegistry $registry): JsonResponse
    {
        $operator = $registry->operator($platform);
        abort_if($operator === null, 404, 'Unknown live platform.');

        if (! $operator->isAvailable()) {
            return response()->json(['message' => $operator->unavailableReason()], 409);
        }

        if ($operator->mode() !== 'account_linked') {
            return response()->json(['message' => 'This platform uses a shared feed. Select a room; no sign-in is required.'], 409);
        }

        $oauth = $operator->oauthConfig();
        $state = Str::random(48);

        PlatformConnection::query()->updateOrCreate(['platform_key' => $platform], ['status' => 'authorizing', 'oauth_state' => $state]);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $oauth['client_id'],
            'redirect_uri' => $oauth['redirect_uri'],
            'state' => $state,
        ]);

        return response()->json([
            'authorize_url' => $oauth['authorize_url'].(str_contains($oauth['authorize_url'], '?') ? '&' : '?').$query,
            'message' => 'Sign in on the operator page in your browser. Authorization alone does not make the feed live.',
        ]);
    }

    public function callback(Request $request, string $platform, PlatformRegistry $registry): Response
    {
        $operator = $registry->operator($platform);
        $connection = PlatformConnection::query()->where('platform_key', $platform)->first();

        if ($operator === null || ! $operator->isAvailable() || $operator->mode() !== 'account_linked' || $connection === null
            || ! is_string($request->query('state')) || $connection->oauth_state === null
            || ! hash_equals($connection->oauth_state, $request->query('state')) || ! is_string($request->query('code'))) {
            return response($this->page('Authorization failed', 'The request could not be verified. Return to the app and try again.'), 400);
        }

        $oauth = $operator->oauthConfig();

        try {
            $token = Http::asForm()->timeout(15)->post($oauth['token_url'], [
                'grant_type' => 'authorization_code',
                'code' => $request->query('code'),
                'redirect_uri' => $oauth['redirect_uri'],
                'client_id' => $oauth['client_id'],
                'client_secret' => $oauth['client_secret'],
            ])->throw()->json();
        } catch (Throwable) {
            $connection->update(['status' => 'failed', 'oauth_state' => null]);

            return response($this->page('Authorization failed', 'The operator did not issue a token. Return to the app.'), 502);
        }

        $connection->update([
            'status' => 'authorized',
            'oauth_state' => null,
            'access_token' => $token['access_token'] ?? null,
            'refresh_token' => $token['refresh_token'] ?? null,
            'token_expires_at' => isset($token['expires_in']) ? CarbonImmutable::now()->addSeconds((int) $token['expires_in']) : null,
        ]);

        return response($this->page('Authorized', 'You can return to Aviator Round Lab. The app shows Live only after fresh feed events arrive.'));
    }

    public function disconnect(string $platform): JsonResponse
    {
        PlatformConnection::query()->where('platform_key', $platform)->update([
            'status' => 'not_connected',
            'access_token' => null,
            'refresh_token' => null,
            'oauth_state' => null,
            'token_expires_at' => null,
        ]);

        return response()->json(['status' => 'not_connected']);
    }

    private function page(string $title, string $message): string
    {
        return '<!doctype html><meta name="viewport" content="width=device-width"><title>'.e($title).'</title><body style="font-family:sans-serif;padding:24px"><h2>'.e($title).'</h2><p>'.e($message).'</p></body>';
    }
}
