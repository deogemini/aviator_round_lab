<?php

namespace App\Forecasting;

use App\Enums\Colour;
use App\Models\Round;
use App\Support\Stats;
use Illuminate\Support\Collection;

/**
 * Next-round range probabilities for SHORT (< 2.00x), MEDIUM (2.00x–9.99x) and FAR (>= 10.00x).
 *
 *  - Baseline: Laplace-smoothed category frequencies of earlier rounds in the same room.
 *  - Feature model: naive Bayes adding the last category, its streak length (1, 2, 3+) and recent
 *    multiplier volatility (std. dev. of ln(multiplier) over 10 rounds, tertiles of training data).
 *
 * Both are trained only on rounds available at issue time.
 */
final class RangeModel
{
    public const CATEGORIES = ['SHORT', 'MEDIUM', 'FAR'];

    public const VOLATILITY_WINDOW = 10;

    public const MIN_TRAINING = 50;

    public static function category(string $multiplier): string
    {
        return match (Colour::fromMultiplier($multiplier)) {
            Colour::Blue => 'SHORT',
            Colour::Purple => 'MEDIUM',
            Colour::Pink => 'FAR',
        };
    }

    /**
     * @param  Collection<int, Round>  $rounds
     * @return array{probabilities: array<string, float>|null, n: int}
     */
    public static function baseline(Collection $rounds): array
    {
        $n = $rounds->count();

        if ($n < self::MIN_TRAINING) {
            return ['probabilities' => null, 'n' => $n];
        }

        $counts = $rounds->countBy(fn (Round $r) => self::category((string) $r->final_multiplier));

        return ['probabilities' => self::normalise(collect(self::CATEGORIES)->mapWithKeys(fn ($c) => [$c => ($counts[$c] ?? 0) + 1])->all()), 'n' => $n];
    }

    /**
     * @param  Collection<int, Round>  $rounds  ascending, ending with the most recent closed round
     * @param  array<int, bool>  $contiguous  $contiguous[$i] is true when round $i-1 → $i has no feed gap
     * @return array{probabilities: array<string, float>|null, n: int, context: array<string, mixed>|null}
     */
    public static function featureModel(Collection $rounds, array $contiguous): array
    {
        $rounds = $rounds->values();
        $categories = $rounds->map(fn (Round $r) => self::category((string) $r->final_multiplier))->all();
        $logs = $rounds->map(fn (Round $r) => log((float) $r->final_multiplier))->all();
        $samples = [];

        for ($j = self::VOLATILITY_WINDOW; $j < count($categories); $j++) {
            if (! self::contiguousRange($contiguous, $j - self::VOLATILITY_WINDOW + 1, $j)) {
                continue;
            }

            $samples[] = ['features' => self::rawFeatures($categories, $logs, $j - 1), 'label' => $categories[$j]];
        }

        $last = count($categories) - 1;

        if (count($samples) < self::MIN_TRAINING || $last < self::VOLATILITY_WINDOW || ! self::contiguousRange($contiguous, $last - self::VOLATILITY_WINDOW + 2, $last)) {
            return ['probabilities' => null, 'n' => count($samples), 'context' => null];
        }

        $volatilities = array_column(array_column($samples, 'features'), 'volatility');
        $cuts = [Stats::percentile($volatilities, 100 / 3), Stats::percentile($volatilities, 200 / 3)];
        $bucket = fn (array $f): array => [
            'last' => $f['last'],
            'streak' => $f['streak'],
            'volatility' => $f['volatility'] <= $cuts[0] ? 'low' : ($f['volatility'] <= $cuts[1] ? 'mid' : 'high'),
        ];

        $prior = array_fill_keys(self::CATEGORIES, 1);
        $likelihood = [];

        foreach ($samples as $sample) {
            $prior[$sample['label']]++;

            foreach ($bucket($sample['features']) as $name => $value) {
                $likelihood[$name][$sample['label']][$value] = ($likelihood[$name][$sample['label']][$value] ?? 0) + 1;
            }
        }

        $current = $bucket(self::rawFeatures($categories, $logs, $last));
        $levels = ['last' => 3, 'streak' => 3, 'volatility' => 3];
        $scores = [];

        foreach (self::CATEGORIES as $category) {
            $logScore = log($prior[$category]);
            $classTotal = $prior[$category] - 1;

            foreach ($current as $name => $value) {
                $logScore += log((($likelihood[$name][$category][$value] ?? 0) + 1) / ($classTotal + $levels[$name]));
            }

            $scores[$category] = $logScore;
        }

        $max = max($scores);

        return [
            'probabilities' => self::normalise(array_map(fn ($s) => exp($s - $max), $scores)),
            'n' => count($samples),
            'context' => $current + ['volatility_value' => round(self::rawFeatures($categories, $logs, $last)['volatility'], 4)],
        ];
    }

    /**
     * @param  array<string, float>  $probabilities
     */
    public static function predicted(array $probabilities): string
    {
        $best = self::CATEGORIES[0];

        foreach (self::CATEGORIES as $category) {
            if ($probabilities[$category] > $probabilities[$best]) {
                $best = $category;
            }
        }

        return $best;
    }

    /**
     * @param  array<int, string>  $categories
     * @param  array<int, float>  $logs
     * @return array{last: string, streak: string, volatility: float}
     */
    private static function rawFeatures(array $categories, array $logs, int $index): array
    {
        $streak = 1;

        for ($i = $index - 1; $i >= 0 && $categories[$i] === $categories[$index]; $i--) {
            $streak++;
        }

        $window = array_slice($logs, $index - self::VOLATILITY_WINDOW + 1, self::VOLATILITY_WINDOW);

        return [
            'last' => $categories[$index],
            'streak' => $streak >= 3 ? '3+' : (string) $streak,
            'volatility' => Stats::stdDev($window) ?? 0.0,
        ];
    }

    /**
     * @param  array<int, bool>  $contiguous
     */
    private static function contiguousRange(array $contiguous, int $from, int $to): bool
    {
        for ($i = max(1, $from); $i <= $to; $i++) {
            if (! ($contiguous[$i] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, float|int>  $weights
     * @return array<string, float>
     */
    private static function normalise(array $weights): array
    {
        $total = array_sum($weights);

        return array_map(fn ($w) => round($w / $total, 6), $weights);
    }
}
