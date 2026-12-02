<?php

namespace App\Forecasting;

use App\Enums\ForecastState;
use App\Models\Forecast;
use App\Models\Round;
use App\Models\RuleVersion;
use App\Models\Stream;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Issues forecasts. Every forecast is saved with its rule version, trigger, issue time, frozen target
 * and window. Unique keys make retries and duplicate triggers idempotent.
 */
class RuleEngine
{
    /**
     * Forecast keys already persisted by this process, to skip redundant inserts for clock rules.
     *
     * @var array<string, true>
     */
    private array $persisted = [];

    public function __construct(private RuleRegistry $registry) {}

    /**
     * @return int number of newly created forecasts
     */
    public function onRoundClosed(Stream $stream, Round $round, CarbonImmutable $issuedAt): int
    {
        if ($round->provider_ended_at === null || $round->final_multiplier === null) {
            return 0;
        }

        $history = RoundHistory::upTo($round, $issuedAt);
        $created = 0;

        foreach ($this->registry->activeAt($issuedAt) as $version) {
            $rule = $this->registry->get($version->rule_code);

            if ($stream->order_only && $rule->usesClockTime()) {
                continue;
            }

            foreach ($rule->onRoundClosed($round, $history, $version, $issuedAt) as $draft) {
                $created += $this->persist($stream, $version, $draft, $issuedAt) ? 1 : 0;
            }
        }

        return $created;
    }

    public function onClock(Stream $stream, CarbonImmutable $now): int
    {
        if ($stream->order_only) {
            return 0;
        }

        $created = 0;

        foreach ($this->registry->activeAt($now) as $version) {
            foreach ($this->registry->get($version->rule_code)->onClock($stream, $version, $now) as $draft) {
                $created += $this->persist($stream, $version, $draft, $now) ? 1 : 0;
            }
        }

        return $created;
    }

    private function persist(Stream $stream, RuleVersion $version, ForecastDraft $draft, CarbonImmutable $issuedAt): bool
    {
        $memoKey = "{$stream->id}|{$version->id}|{$draft->key}";

        if ($draft->triggerRound === null && isset($this->persisted[$memoKey])) {
            return false;
        }

        $this->persisted[$memoKey] = true;

        $issuedLate = $draft->windowStartsAt !== null && $issuedAt >= $draft->windowStartsAt;

        $inserted = DB::table('forecasts')->insertOrIgnore([
            'stream_id' => $stream->id,
            'rule_version_id' => $version->id,
            'rule_code' => $version->rule_code,
            'mode' => $stream->source->value,
            'forecast_key' => $draft->key,
            'variant' => $draft->variant,
            'target_kind' => $draft->kind,
            'target_description' => $draft->targetDescription,
            'target' => json_encode($draft->target),
            'issued_at' => $issuedAt->format('Y-m-d H:i:s.vP'),
            'window_starts_at' => $draft->windowStartsAt?->format('Y-m-d H:i:s.vP'),
            'window_ends_at' => $draft->windowEndsAt?->format('Y-m-d H:i:s.vP'),
            'anchor_round_id' => $draft->anchorRound?->id,
            'horizon_rounds' => $draft->horizonRounds,
            'state' => $issuedLate ? ForecastState::Unscored->value : ForecastState::Pending->value,
            'unscored_reason' => $issuedLate ? 'issued_after_window_opened' : null,
            'scored_at' => $issuedLate ? $issuedAt->format('Y-m-d H:i:s.vP') : null,
            'features' => json_encode($draft->features),
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;

        if ($draft->triggerRound !== null) {
            $forecastId = Forecast::query()
                ->where('stream_id', $stream->id)
                ->where('rule_version_id', $version->id)
                ->where('forecast_key', $draft->key)
                ->value('id');

            DB::table('forecast_triggers')->insertOrIgnore([
                'forecast_id' => $forecastId,
                'round_id' => $draft->triggerRound->id,
                'triggered_at' => $draft->triggerRound->provider_ended_at->format('Y-m-d H:i:s.vP'),
                'multiplier' => $draft->triggerRound->final_multiplier,
                'created_at' => now(),
            ]);
        }

        return $inserted;
    }
}
