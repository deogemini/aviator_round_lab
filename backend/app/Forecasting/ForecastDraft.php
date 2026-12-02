<?php

namespace App\Forecasting;

use App\Models\Round;
use Carbon\CarbonImmutable;

/**
 * A forecast a rule wants to issue. The target and window are fixed here, before any outcome exists.
 */
final readonly class ForecastDraft
{
    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $features
     */
    public function __construct(
        public string $key,
        public string $kind,
        public array $target,
        public string $targetDescription,
        public ?CarbonImmutable $windowStartsAt = null,
        public ?CarbonImmutable $windowEndsAt = null,
        public ?Round $anchorRound = null,
        public ?int $horizonRounds = null,
        public ?Round $triggerRound = null,
        public ?string $variant = null,
        public array $features = [],
    ) {}
}
