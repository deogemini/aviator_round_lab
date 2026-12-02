<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Decimal-string helpers for displayed multipliers. Never uses floats.
 */
final class Multiplier
{
    public static function isValid(mixed $value): bool
    {
        if (! is_string($value) && ! is_int($value)) {
            return false;
        }

        $value = (string) $value;

        return preg_match('/^\d{1,8}(\.\d+)?$/', $value) === 1 && bccomp($value, '1.00', 2) >= 0;
    }

    /**
     * Normalise to the two-decimal displayed value. Extra decimals are truncated, as displayed.
     */
    public static function normalize(string|int $value): string
    {
        $value = (string) $value;

        if (! self::isValid($value)) {
            throw new InvalidArgumentException("Invalid multiplier [{$value}].");
        }

        return bcadd($value, '0', 2);
    }

    public static function equals(string $a, string $b): bool
    {
        return bccomp(self::normalize($a), self::normalize($b), 2) === 0;
    }

    public static function atLeast(string $value, string $threshold): bool
    {
        return bccomp(self::normalize($value), self::normalize($threshold), 2) >= 0;
    }

    /**
     * @param  array<int, string>  $candidates
     */
    public static function in(string $value, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if (self::equals($value, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
