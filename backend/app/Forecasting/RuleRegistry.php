<?php

namespace App\Forecasting;

use App\Forecasting\Rules\BalancedTwoBluesRule;
use App\Forecasting\Rules\BlueIndicatorRule;
use App\Forecasting\Rules\BlueStreakRule;
use App\Forecasting\Rules\ColourRecurrenceRule;
use App\Forecasting\Rules\ElevenXRule;
use App\Forecasting\Rules\FivePurplesRule;
use App\Forecasting\Rules\ForecastRule;
use App\Forecasting\Rules\FourPurplesRatioRule;
use App\Forecasting\Rules\FourPurplesTwoBluesRule;
use App\Forecasting\Rules\HourlyPinkSlotRule;
use App\Forecasting\Rules\OneXStreakRule;
use App\Forecasting\Rules\PurplePurpleBlueRule;
use App\Forecasting\Rules\QuietMinute41Rule;
use App\Models\RuleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class RuleRegistry
{
    /**
     * @var array<string, ForecastRule>|null
     */
    private ?array $rules = null;

    /**
     * Enabled versions, refreshed at most every 15 seconds (new versions are picked up quickly).
     *
     * @var Collection<int, RuleVersion>|null
     */
    private ?Collection $versions = null;

    private ?CarbonImmutable $versionsLoadedAt = null;

    public function forgetCachedVersions(): void
    {
        $this->versions = null;
        $this->versionsLoadedAt = null;
    }

    /**
     * @return array<string, ForecastRule>
     */
    public function all(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $rules = [
            new ColourRecurrenceRule('A_PURPLE', 'purple'),
            new ColourRecurrenceRule('A_PINK', 'pink'),
            new ElevenXRule,
            new BlueIndicatorRule,
            new HourlyPinkSlotRule('H_PINK_02_03'),
            new HourlyPinkSlotRule('H_PINK_08_09'),
            new HourlyPinkSlotRule('H_PINK_20_22'),
            new HourlyPinkSlotRule('H_PINK_28_30'),
            new HourlyPinkSlotRule('H_PINK_38_39'),
            new HourlyPinkSlotRule('H_PINK_55_57'),
            app(QuietMinute41Rule::class),
            new BalancedTwoBluesRule,
            new BlueStreakRule,
            new FivePurplesRule,
            new PurplePurpleBlueRule('S4_PPB_5X'),
            new PurplePurpleBlueRule('S4_PPB_PINK'),
            new FourPurplesTwoBluesRule(fallback: false),
            new FourPurplesTwoBluesRule(fallback: true),
            new FourPurplesRatioRule,
            new OneXStreakRule,
        ];

        return $this->rules = collect($rules)->keyBy(fn (ForecastRule $rule) => $rule->code())->all();
    }

    public function get(string $code): ForecastRule
    {
        return $this->all()[$code] ?? throw new InvalidArgumentException("Unknown rule [{$code}].");
    }

    /**
     * Create version 1 of every rule from config if it does not exist yet.
     */
    public function ensureDefaults(?CarbonImmutable $effectiveFrom = null): void
    {
        foreach (config('lab.rules') as $code => $definition) {
            if (RuleVersion::query()->where('rule_code', $code)->exists()) {
                continue;
            }

            RuleVersion::query()->create([
                'rule_code' => $code,
                'version' => 1,
                'params' => $definition['params'],
                'enabled' => $definition['enabled'],
                'effective_from' => $effectiveFrom ?? CarbonImmutable::parse('2000-01-01T00:00:00Z'),
                'notes' => 'Initial version from config/lab.php',
            ]);
            $this->forgetCachedVersions();
        }
    }

    /**
     * Freeze a new parameter set. The previous version stops at $effectiveFrom; forecasts already
     * issued keep their original version, target and window.
     *
     * @param  array<string, mixed>  $params
     */
    public function createVersion(string $code, array $params, bool $enabled, ?string $notes = null, ?CarbonImmutable $effectiveFrom = null): RuleVersion
    {
        $rule = $this->get($code);
        $effectiveFrom ??= CarbonImmutable::now();

        if ($enabled && ($missing = $rule->missingDefinition($params)) !== null) {
            throw new InvalidArgumentException($missing);
        }

        $current = $this->current($code);
        $current?->update(['effective_until' => $effectiveFrom]);
        $this->forgetCachedVersions();

        return RuleVersion::query()->create([
            'rule_code' => $code,
            'version' => ($current?->version ?? 0) + 1,
            'params' => $params,
            'enabled' => $enabled,
            'effective_from' => $effectiveFrom,
            'notes' => $notes,
        ]);
    }

    public function current(string $code): ?RuleVersion
    {
        return RuleVersion::query()->where('rule_code', $code)->orderByDesc('version')->first();
    }

    /**
     * Versions in force at a moment (provider or issue time).
     *
     * @return Collection<int, RuleVersion>
     */
    public function activeAt(CarbonImmutable $at): Collection
    {
        if ($this->versionsLoadedAt === null || $this->versionsLoadedAt->diffInSeconds(CarbonImmutable::now(), true) > 15) {
            if (RuleVersion::query()->doesntExist()) {
                $this->ensureDefaults();
            }

            $this->versions = RuleVersion::query()->where('enabled', true)->get();
            $this->versionsLoadedAt = CarbonImmutable::now();
        }

        return $this->versions
            ->filter(fn (RuleVersion $v) => $v->effective_from <= $at && ($v->effective_until === null || $v->effective_until > $at))
            ->filter(fn (RuleVersion $v) => isset($this->all()[$v->rule_code]) && $this->get($v->rule_code)->missingDefinition($v->params) === null)
            ->values();
    }
}
