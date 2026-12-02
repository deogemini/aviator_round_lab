<?php

namespace App\Forecasting;

use App\Enums\ForecastState;
use App\Models\EventTimeForecast;
use App\Models\Forecast;
use App\Models\ForecastTrigger;
use App\Models\NextRoundEstimate;
use App\Models\RuleVersion;
use App\Models\Stream;
use App\Support\Stats;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Builds the separate scorecards for one stream (one platform, room and data source):
 *  1. multiplier / colour forecasts per rule version and variant, against matched baselines;
 *  2. flight-duration estimates (seconds);
 *  3. next-round range probabilities (accuracy, FAR precision, calibration);
 *  4. "Estimated time of next event above 7x" (seconds);
 *  5. the 1.20x paper simulation.
 * A colour or multiplier hit never contributes to any timing scorecard.
 */
class PerformanceReport
{
    public function __construct(
        private RuleRegistry $registry,
        private BaselineCalculator $baselines,
        private CoverageService $coverage,
        private PaperSimulation $simulation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Stream $stream): array
    {
        $this->registry->ensureDefaults();

        return [
            'stream' => ['id' => $stream->id, 'platform' => $stream->platform_key, 'room' => $stream->room_label, 'source' => $stream->source->value],
            'source_label' => match (true) {
                $stream->order_only => 'Imported history (replay of pasted results, round order only — not issued live)',
                $stream->source->value === 'demo' => 'Demo statistics (simulated data)',
                $stream->source->value === 'replay' => 'Historical replay statistics (not issued live)',
                default => 'Live-issued forecast statistics',
            },
            'order_only' => (bool) $stream->order_only,
            'minimum_scored_for_comparison' => (int) config('lab.minimum_scored_for_comparison'),
            'rules' => $this->rules($stream),
            'duration' => $this->durationScorecard($stream),
            'range' => $this->rangeScorecard($stream),
            'event_timing' => $this->eventTimingScorecard($stream),
            'simulation' => $this->simulationReport($stream),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rules(Stream $stream): array
    {
        $versions = RuleVersion::query()->orderBy('rule_code')->orderBy('version')->get()->groupBy('rule_code');
        $output = [];

        foreach ($this->registry->all() as $code => $rule) {
            foreach ($versions->get($code, collect()) as $version) {
                $forecasts = Forecast::query()->where('stream_id', $stream->id)->where('rule_version_id', $version->id)->get();

                if ($forecasts->isEmpty() && $version->effective_until !== null) {
                    continue;
                }

                [$from, $to] = $this->period($stream, $version);
                $spec = $rule->baseline($version->params);
                $notApplicable = $stream->order_only && $rule->usesClockTime()
                    ? 'Not applicable: imported history has round order but no round times.'
                    : null;
                $baseline = ($notApplicable === null && $from && $to && $from < $to && $rule->missingDefinition($version->params) === null)
                    ? $this->baselines->compute($stream->id, $from, $to, $spec)
                    : ['rate' => null, 'windows' => 0, 'hits' => 0];

                $variantNames = $this->variantNames($code, $version, $forecasts);
                $rows = [$this->row('All triggers', $forecasts, $baseline)];

                foreach ($variantNames as $variant) {
                    $rows[] = $this->row($variant, $forecasts->where('variant', $variant), $baseline);
                }

                $output[] = $rule->describe($version) + [
                    'not_applicable' => $notApplicable,
                    'evaluation_period' => ['from' => $from?->toIso8601ZuluString(), 'to' => $to?->toIso8601ZuluString()],
                    'baseline_description' => $this->baselineDescription($spec),
                    'variants' => $rows,
                    'sequence_summary' => $code === 'S5_FALLBACK_ABOVE_4X' ? $this->s5Summary($stream) : null,
                ];
            }
        }

        return $output;
    }

    /**
     * @param  Collection<int, Forecast>  $forecasts
     * @return array<int, string>
     */
    private function variantNames(string $code, RuleVersion $version, Collection $forecasts): array
    {
        $names = match ($code) {
            'C_BLUE_INDICATORS' => array_map(fn ($v) => 'indicator '.bcadd($v, '0', 2).'x', $version->params['trigger_multipliers']),
            'S2_BLUE_STREAK' => array_map(fn ($l) => "streak {$l}", $version->params['streak_lengths']),
            default => [],
        };

        return array_values(array_unique(array_merge($names, $forecasts->pluck('variant')->filter()->unique()->all())));
    }

    /**
     * @param  Collection<int, Forecast>  $forecasts
     * @param  array{rate: float|null, windows: int, hits: int}  $baseline
     * @return array<string, mixed>
     */
    private function row(string $label, Collection $forecasts, array $baseline): array
    {
        $hits = $forecasts->where('state', ForecastState::Hit)->count();
        $misses = $forecasts->where('state', ForecastState::Miss)->count();
        $unscored = $forecasts->where('state', ForecastState::Unscored)->count();
        $pending = $forecasts->where('state', ForecastState::Pending)->count();
        $scored = $hits + $misses;
        $triggerRows = $forecasts->isEmpty() ? 0 : ForecastTrigger::query()->whereIn('forecast_id', $forecasts->pluck('id'))->count();
        $hitRate = Stats::rate($hits, $scored);
        $difference = ($hitRate !== null && $baseline['rate'] !== null) ? round(($hitRate - $baseline['rate']) * 100, 1) : null;

        return [
            'variant' => $label,
            'triggers' => max($triggerRows, $forecasts->count()),
            'forecasts' => $forecasts->count(),
            'hits' => $hits,
            'misses' => $misses,
            'unscored' => $unscored,
            'pending' => $pending,
            'scored' => $scored,
            'hit_rate' => $hitRate !== null ? round($hitRate, 4) : null,
            'baseline_rate' => $baseline['rate'] !== null ? round($baseline['rate'], 4) : null,
            'baseline_windows' => $baseline['windows'],
            'difference_pp' => $difference,
            'verdict' => $this->verdict($scored, $hitRate, $baseline['rate']),
        ];
    }

    private function verdict(int $scored, ?float $hitRate, ?float $baselineRate): string
    {
        if ($scored === 0 || $hitRate === null) {
            return 'No scored forecasts yet';
        }

        if ($baselineRate === null) {
            return 'Baseline unavailable (no fully observed control windows)';
        }

        $minimum = (int) config('lab.minimum_scored_for_comparison');
        $direction = $hitRate < $baselineRate ? 'Worse than baseline' : ($hitRate > $baselineRate ? 'Better than baseline' : 'Equal to baseline');

        if ($scored < $minimum) {
            return "{$direction} — insufficient data ({$scored} scored, need {$minimum})";
        }

        $standardError = sqrt(max($baselineRate * (1 - $baselineRate), 1e-9) / $scored);

        if (abs($hitRate - $baselineRate) < 2 * $standardError) {
            return "{$direction}, but within normal random variation";
        }

        return $direction;
    }

    /**
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private function period(Stream $stream, RuleVersion $version): array
    {
        $first = $this->coverage->intervals($stream->id)->first()?->starts_at;
        $last = $this->coverage->coveredUntil($stream->id);

        if ($first === null || $last === null) {
            return [null, null];
        }

        $from = $version->effective_from->max($first);
        $to = $version->effective_until ? $version->effective_until->min($last) : $last;

        return [$from, $to];
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function baselineDescription(array $spec): string
    {
        $target = TargetMatcher::describe($spec['target']);

        if ($spec['kind'] === 'clock_window') {
            $text = "Share of all fully observed {$spec['minutes']}-minute windows (minute-aligned) in this room and period containing {$target}";

            return isset($spec['condition'])
                ? $text.", restricted to windows whose matching earlier {$spec['condition']['length_minutes']}-minute window was fully observed and pink-free."
                : $text.'.';
        }

        return "Share of all gap-free runs of {$spec['horizon']} consecutive rounds in this room and period containing {$target}.";
    }

    /**
     * @return array<string, int>
     */
    private function s5Summary(Stream $stream): array
    {
        $primary = Forecast::query()->where('stream_id', $stream->id)->where('rule_code', 'S5_PURPLE_AFTER_TWO_BLUES')->get()->keyBy(fn ($f) => $f->features['anchor_round_id'] ?? null);
        $fallback = Forecast::query()->where('stream_id', $stream->id)->where('rule_code', 'S5_FALLBACK_ABOVE_4X')->get();

        return [
            'anchors_with_primary_forecast' => $primary->count(),
            'primary_hits' => $primary->where('state', ForecastState::Hit)->count(),
            'fallback_forecasts' => $fallback->count(),
            'only_fallback_succeeded' => $fallback->where('state', ForecastState::Hit)
                ->filter(fn ($f) => ($primary[$f->features['anchor_round_id'] ?? 0] ?? null)?->state === ForecastState::Miss)->count(),
            'both_failed' => $fallback->where('state', ForecastState::Miss)
                ->filter(fn ($f) => ($primary[$f->features['anchor_round_id'] ?? 0] ?? null)?->state === ForecastState::Miss)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function durationScorecard(Stream $stream): array
    {
        $estimates = NextRoundEstimate::query()->where('stream_id', $stream->id)->get();
        $scored = $estimates->where('state', NextRoundEstimate::STATE_SCORED)->whereNotNull('actual_ms');
        $historical = $scored->whereNotNull('historical_median_ms');
        $both = $historical->whereNotNull('feature_median_ms');
        $minimum = (int) config('lab.minimum_duration_sample');

        $status = match (true) {
            $estimates->where('state', NextRoundEstimate::STATE_SCORED)->isNotEmpty() && $scored->isEmpty() => 'Timing accuracy unavailable',
            $historical->count() < $minimum => 'Insufficient data',
            default => 'ok',
        };

        return [
            'label' => 'Historical flight-duration estimate',
            'status' => $stream->rounds()->whereNotNull('duration_ms')->doesntExist() && $stream->rounds()->exists() ? 'Timing accuracy unavailable' : $status,
            'historical_only' => $this->durationStats($historical, 'historical'),
            'same_rounds_comparison' => [
                'n' => $both->count(),
                'historical_median' => $this->durationStats($both, 'historical'),
                'feature_based' => $this->durationStats($both, 'feature') + ['feature' => 'Median of earlier rounds that followed a round of the same colour'],
                'status' => $both->count() < $minimum ? 'Insufficient data' : 'ok',
            ],
            'pending' => $estimates->where('state', NextRoundEstimate::STATE_PENDING)->count(),
            'unscored' => $estimates->where('state', NextRoundEstimate::STATE_UNSCORED)->countBy('unscored_reason')->all(),
            'note' => 'Scored only by absolute error in seconds. Colour and multiplier forecasts never count as timing successes. The exact crash second is not known in advance.',
        ];
    }

    /**
     * @param  Collection<int, NextRoundEstimate>  $estimates
     * @return array<string, mixed>
     */
    private function durationStats(Collection $estimates, string $prefix): array
    {
        $errors = $estimates->map(fn ($e) => abs($e->actual_ms - $e->{"{$prefix}_median_ms"}) / 1000)->all();
        $inside = $estimates->filter(fn ($e) => $e->actual_ms >= $e->{"{$prefix}_p25_ms"} && $e->actual_ms <= $e->{"{$prefix}_p75_ms"})->count();

        return [
            'n' => $estimates->count(),
            'mean_absolute_error_seconds' => $errors === [] ? null : round(Stats::mean($errors), 2),
            'inside_middle_50_rate' => Stats::rate($inside, $estimates->count()) !== null ? round($inside / $estimates->count(), 4) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rangeScorecard(Stream $stream): array
    {
        $scored = NextRoundEstimate::query()
            ->where('stream_id', $stream->id)
            ->where('state', NextRoundEstimate::STATE_SCORED)
            ->whereNotNull('actual_category')
            ->whereNotNull('range_baseline')
            ->whereNotNull('range_feature')
            ->get();

        $models = ['baseline' => 'range_baseline', 'feature_model' => 'range_feature'];
        $result = [];

        foreach ($models as $name => $column) {
            $correct = 0;
            $brier = 0.0;
            $logLoss = 0.0;
            $farPredicted = 0;
            $farCorrect = 0;
            $bins = [];

            foreach ($scored as $estimate) {
                $probabilities = $estimate->{$column};
                $predicted = RangeModel::predicted($probabilities);
                $hit = $predicted === $estimate->actual_category;
                $correct += $hit ? 1 : 0;
                $logLoss -= log(max($probabilities[$estimate->actual_category], 1e-9));

                foreach (RangeModel::CATEGORIES as $category) {
                    $brier += ($probabilities[$category] - ($category === $estimate->actual_category ? 1 : 0)) ** 2;
                }

                if ($predicted === 'FAR') {
                    $farPredicted++;
                    $farCorrect += $hit ? 1 : 0;
                }

                $confidence = $probabilities[$predicted];
                $bin = (int) min(9, floor(($confidence + 0.05) * 10));
                $bins[$bin] ??= ['n' => 0, 'succeeded' => 0, 'mean_confidence' => 0.0];
                $bins[$bin]['n']++;
                $bins[$bin]['succeeded'] += $hit ? 1 : 0;
                $bins[$bin]['mean_confidence'] += $confidence;
            }

            ksort($bins);
            $n = $scored->count();

            $result[$name] = [
                'accuracy' => $n ? round($correct / $n, 4) : null,
                'brier_score' => $n ? round($brier / $n, 4) : null,
                'log_loss' => $n ? round($logLoss / $n, 4) : null,
                'far_predicted' => $farPredicted,
                'far_correct' => $farCorrect,
                'far_precision' => $farPredicted ? round($farCorrect / $farPredicted, 4) : null,
                'calibration' => collect($bins)->map(fn ($b, $bin) => [
                    'confidence_band' => sprintf('%d%%', $bin * 10),
                    'range' => sprintf('%.2f–%.2f', $bin / 10 - 0.05, $bin / 10 + 0.05),
                    'n' => $b['n'],
                    'mean_confidence' => round($b['mean_confidence'] / $b['n'], 4),
                    'actual_success_rate' => round($b['succeeded'] / $b['n'], 4),
                ])->values()->all(),
            ];
        }

        $actualCounts = $scored->countBy('actual_category');

        return [
            'label' => 'Next-round range (SHORT < 2.00x, MEDIUM 2.00x–9.99x, FAR ≥ 10.00x)',
            'n' => $scored->count(),
            'status' => $scored->count() < (int) config('lab.minimum_scored_for_comparison') ? 'Insufficient data' : 'ok',
            'actual_distribution' => collect(RangeModel::CATEGORIES)->mapWithKeys(fn ($c) => [$c => $actualCounts[$c] ?? 0])->all(),
            'baseline_description' => 'Category frequencies of earlier rounds in this room; its top category is the most-frequent-category baseline.',
            'feature_description' => 'Adds last category, its streak length and recent multiplier volatility (naive Bayes, trained only on earlier rounds).',
            'models' => $result,
            'seventy_percent_check' => [
                'baseline' => collect($result['baseline']['calibration'])->firstWhere('confidence_band', '70%'),
                'feature_model' => collect($result['feature_model']['calibration'])->firstWhere('confidence_band', '70%'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function eventTimingScorecard(Stream $stream): array
    {
        $forecasts = EventTimeForecast::query()->where('stream_id', $stream->id)->get();
        $scored = $forecasts->where('state', 'scored');
        $both = $scored->whereNotNull('baseline_error_ms');
        $seconds = fn (Collection $items, string $column) => $items->isEmpty() ? null : round($items->avg($column) / 1000, 2);

        return [
            'label' => 'Estimated time of next event above 7x',
            'definition' => 'Qualifying event: final multiplier strictly above 7.00x. Prediction = second event time + (second − first). Scored against the first subsequent qualifying event.',
            'baseline_definition' => 'Second event time + median of previously observed gap-free qualifying intervals.',
            'forecasts' => $forecasts->count(),
            'pending' => $forecasts->where('state', 'pending')->count(),
            'unscored' => $forecasts->where('state', 'unscored')->count(),
            'scored' => $scored->count(),
            'extrapolation_mae_seconds' => $seconds($scored, 'error_ms'),
            'same_events_comparison' => [
                'n' => $both->count(),
                'extrapolation_mae_seconds' => $seconds($both, 'error_ms'),
                'median_interval_baseline_mae_seconds' => $seconds($both, 'baseline_error_ms'),
            ],
            'status' => match (true) {
                (bool) $stream->order_only => 'Not applicable (imported history has no round times)',
                $both->count() < (int) config('lab.minimum_duration_sample') => 'Insufficient data',
                default => 'ok',
            },
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function simulationReport(Stream $stream): ?array
    {
        $first = $this->coverage->intervals($stream->id)->first()?->starts_at;
        $last = $this->coverage->coveredUntil($stream->id);

        return ($first && $last) ? $this->simulation->run($stream->id, $first, $last) : null;
    }
}
