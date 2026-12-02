<?php

namespace App\Support;

final class Stats
{
    /**
     * Linear-interpolated percentile (0–100) of numeric values.
     *
     * @param  array<int, int|float>  $values
     */
    public static function percentile(array $values, float $percent): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $position = ($percent / 100) * (count($values) - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        return $values[$lower] + ($values[$upper] - $values[$lower]) * ($position - $lower);
    }

    /**
     * @param  array<int, int|float>  $values
     */
    public static function median(array $values): ?float
    {
        return self::percentile($values, 50);
    }

    /**
     * @param  array<int, int|float>  $values
     */
    public static function mean(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    /**
     * @param  array<int, int|float>  $values
     */
    public static function stdDev(array $values): ?float
    {
        $mean = self::mean($values);

        if ($mean === null || count($values) < 2) {
            return null;
        }

        $sum = array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values));

        return sqrt($sum / (count($values) - 1));
    }

    public static function rate(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : $part / $whole;
    }
}
