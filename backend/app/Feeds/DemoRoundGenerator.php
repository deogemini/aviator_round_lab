<?php

namespace App\Feeds;

/**
 * Seeded, deterministic demo outcomes. Each round's outcome depends only on (seed, room, index)
 * and is generated without any reference to the prediction rules or past outcomes.
 */
final class DemoRoundGenerator
{
    private const TWO_POW_52 = '4503599627370496';

    public const BETTING_PHASE_MS = 6000;

    public const GROWTH_PER_SECOND = 0.06;

    public function __construct(private int $seed, private string $roomKey) {}

    /**
     * @return array{index: int, round_id: string, multiplier: string, flight_ms: int}
     */
    public function round(int $index): array
    {
        $multiplier = $this->crashMultiplier($index);
        $flightSeconds = log((float) $multiplier) / self::GROWTH_PER_SECOND;
        $jitterMs = $this->uniformInt($index, 'jitter', 400);

        return [
            'index' => $index,
            'round_id' => sprintf('%s-%07d', $this->roomKey, $index),
            'multiplier' => $multiplier,
            'flight_ms' => (int) round($flightSeconds * 1000) + $jitterMs,
        ];
    }

    /**
     * Crash point with a 3% edge: floor(97 / (1 - u)) / 100, computed in exact integer arithmetic.
     */
    public function crashMultiplier(int $index): string
    {
        $r = $this->random52($index, 'crash');
        $cents = bcdiv(bcmul('97', self::TWO_POW_52), bcsub(self::TWO_POW_52, $r), 0);

        if (bccomp($cents, '100') < 0) {
            $cents = '100';
        }

        if (bccomp($cents, '1000000') > 0) {
            $cents = '1000000';
        }

        return bcdiv($cents, '100', 2);
    }

    /**
     * Displayed in-flight multiplier at an elapsed time, never above the final multiplier.
     */
    public static function multiplierAt(int $elapsedMs, string $final): string
    {
        $cents = (int) floor(100 * exp(self::GROWTH_PER_SECOND * $elapsedMs / 1000));
        $value = bcdiv((string) max(100, $cents), '100', 2);

        return bccomp($value, $final, 2) > 0 ? $final : $value;
    }

    private function random52(int $index, string $purpose): string
    {
        $hex = substr(hash('sha256', "{$this->seed}|{$this->roomKey}|{$index}|{$purpose}"), 0, 13);

        return (string) hexdec($hex);
    }

    private function uniformInt(int $index, string $purpose, int $max): int
    {
        return (int) bcmod($this->random52($index, $purpose), (string) $max);
    }
}
