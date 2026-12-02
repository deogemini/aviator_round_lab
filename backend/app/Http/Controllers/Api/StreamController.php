<?php

namespace App\Http\Controllers\Api;

use App\Feeds\StreamStatus;
use App\Forecasting\ObservationService;
use App\Forecasting\PerformanceReport;
use App\Http\Controllers\Controller;
use App\Http\Requests\RoundFilterRequest;
use App\Http\Resources\EventTimeForecastResource;
use App\Http\Resources\NextRoundEstimateResource;
use App\Http\Resources\RoundResource;
use App\Models\EventTimeForecast;
use App\Models\Forecast;
use App\Models\LabSetting;
use App\Models\NextRoundEstimate;
use App\Models\Round;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StreamController extends Controller
{
    public function live(Stream $stream, StreamStatus $status): JsonResponse
    {
        $current = Round::query()->where('stream_id', $stream->id)->latest('id')->first();
        $lastClosed = Round::query()->where('stream_id', $stream->id)->closedInOrder()->reorder()->orderByDesc('provider_ended_at')->first();
        $estimate = NextRoundEstimate::query()
            ->with(['afterRound', 'targetRound'])
            ->where('stream_id', $stream->id)
            ->latest('id')
            ->first();

        return response()->json([
            'stream' => $this->streamPayload($stream),
            'status' => $status->for($stream),
            'server_time' => CarbonImmutable::now()->toIso8601ZuluString('millisecond'),
            'current_round' => $current ? new RoundResource($current) : null,
            'last_closed_round' => $lastClosed ? new RoundResource($lastClosed) : null,
            'next_round_estimate' => $estimate ? new NextRoundEstimateResource($estimate) : null,
            'event_timing' => ($timing = EventTimeForecast::query()->where('stream_id', $stream->id)->latest('id')->first()) ? new EventTimeForecastResource($timing) : null,
            'pending_forecasts' => Forecast::query()->where('stream_id', $stream->id)->where('state', 'pending')->count(),
            'recent_rounds' => RoundResource::collection(
                Round::query()->where('stream_id', $stream->id)->closedInOrder()->reorder()->orderByDesc('provider_ended_at')->limit(20)->get()
            ),
        ]);
    }

    public function rounds(RoundFilterRequest $request, Stream $stream): AnonymousResourceCollection
    {
        $query = Round::query()
            ->where('stream_id', $stream->id)
            ->where('state', Round::STATE_CLOSED)
            ->when($request->validated('colour'), fn ($q, $colour) => $q->where('colour', $colour))
            ->when($request->validated('min_multiplier'), fn ($q, $min) => $q->where('final_multiplier', '>=', $min))
            ->when($request->validated('max_multiplier'), fn ($q, $max) => $q->where('final_multiplier', '<=', $max))
            ->when($request->validated('from'), fn ($q, $from) => $q->where('provider_ended_at', '>=', CarbonImmutable::parse($from)->utc()))
            ->when($request->validated('to'), fn ($q, $to) => $q->where('provider_ended_at', '<', CarbonImmutable::parse($to)->utc()))
            ->orderByDesc('provider_ended_at')
            ->orderByDesc('id');

        return RoundResource::collection($query->paginate((int) ($request->validated('per_page') ?? 50)));
    }

    public function observations(Stream $stream, ObservationService $observations): JsonResponse
    {
        $lookback = (int) request()->integer('lookback', LabSetting::lookbackRounds());

        return response()->json($observations->summary($stream, max(10, min($lookback, 5000))));
    }

    public function performance(Stream $stream, PerformanceReport $report): JsonResponse
    {
        return response()->json($report->build($stream));
    }

    public function estimates(Stream $stream): AnonymousResourceCollection
    {
        return NextRoundEstimateResource::collection(
            NextRoundEstimate::query()->with(['afterRound', 'targetRound'])->where('stream_id', $stream->id)->latest('id')->paginate(50)
        );
    }

    public function eventTiming(Stream $stream): AnonymousResourceCollection
    {
        return EventTimeForecastResource::collection(
            EventTimeForecast::query()->where('stream_id', $stream->id)->latest('id')->paginate(50)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function streamPayload(Stream $stream): array
    {
        return [
            'id' => $stream->id,
            'platform_key' => $stream->platform_key,
            'platform_name' => config("lab.platforms.{$stream->platform_key}.name", $stream->platform_key),
            'room_key' => $stream->room_key,
            'room_label' => $stream->room_label,
            'source' => $stream->source->value,
        ];
    }
}
