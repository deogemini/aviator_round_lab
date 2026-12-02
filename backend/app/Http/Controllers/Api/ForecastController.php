<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ForecastResource;
use App\Http\Resources\RoundResource;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\Stream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ForecastController extends Controller
{
    public function index(Request $request, Stream $stream): AnonymousResourceCollection
    {
        $request->validate([
            'state' => ['nullable', 'in:pending,hit,miss,unscored'],
            'rule' => ['nullable', 'string', 'max:40'],
        ], ['state.in' => 'State must be pending, hit, miss or unscored.']);

        $forecasts = Forecast::query()
            ->with(['ruleVersion', 'anchorRound', 'matchedRound'])
            ->withCount('triggers')
            ->where('stream_id', $stream->id)
            ->when($request->input('state'), fn ($q, $state) => $q->where('state', $state))
            ->when($request->input('rule'), fn ($q, $rule) => $q->where('rule_code', $rule))
            ->orderByRaw("case when state = 'pending' then 0 else 1 end")
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(50);

        return ForecastResource::collection($forecasts);
    }

    public function show(Forecast $forecast): JsonResponse
    {
        $forecast->load(['ruleVersion', 'anchorRound', 'matchedRound', 'triggers.round'])->loadCount('triggers');

        $windowRounds = match (true) {
            $forecast->target_kind === Forecast::KIND_CLOCK_MINUTE => Round::query()
                ->where('stream_id', $forecast->stream_id)
                ->closedInOrder()
                ->where('provider_ended_at', '>=', $forecast->window_starts_at)
                ->where('provider_ended_at', '<', $forecast->window_ends_at)
                ->get(),
            $forecast->anchorRound !== null => Round::query()
                ->where('stream_id', $forecast->stream_id)
                ->closedInOrder()
                ->where('provider_ended_at', '>', $forecast->anchorRound->provider_ended_at)
                ->limit($forecast->horizon_rounds)
                ->get(),
            default => collect(),
        };

        return response()->json([
            'forecast' => new ForecastResource($forecast),
            'triggers' => $forecast->triggers->map(fn ($trigger) => [
                'round' => new RoundResource($trigger->round),
                'triggered_at' => $trigger->triggered_at->toIso8601ZuluString('millisecond'),
                'multiplier' => (string) $trigger->multiplier,
            ]),
            'window_rounds' => RoundResource::collection($windowRounds),
        ]);
    }
}
