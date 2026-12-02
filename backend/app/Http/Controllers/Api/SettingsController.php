<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingsRequest;
use App\Models\LabSetting;
use Illuminate\Http\JsonResponse;

class SettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        foreach ($request->validated() as $key => $value) {
            LabSetting::putValue($key, $value);
        }

        return response()->json($this->payload());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'display_timezone' => LabSetting::displayTimezone(),
            'lookback_rounds' => LabSetting::lookbackRounds(),
            'feed_stale_seconds' => (int) config('lab.feed_stale_seconds'),
            'coverage_gap_seconds' => (int) config('lab.coverage_gap_seconds'),
            'scoring_grace_seconds' => (int) config('lab.scoring_grace_seconds'),
            'available_timezones' => ['Africa/Dar_es_Salaam', 'Africa/Nairobi', 'UTC', 'Europe/London', 'Asia/Dubai'],
            'realtime' => [
                'protocol' => 'pusher',
                'app_key' => config('reverb.apps.apps.0.key'),
                'port' => (int) (config('lab.realtime.public_port') ?? config('reverb.apps.apps.0.options.port', 8080)),
                'scheme' => (config('lab.realtime.public_scheme') ?? config('reverb.apps.apps.0.options.scheme', 'http')) === 'https' ? 'wss' : 'ws',
                'channel_pattern' => 'private-lab.stream.{id}',
                'auth_endpoint' => '/api/broadcasting/auth',
                'event' => 'stream.updated',
            ],
        ];
    }
}
