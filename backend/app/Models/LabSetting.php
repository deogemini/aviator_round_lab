<?php

namespace App\Models;

class LabSetting extends LabModel
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $setting = self::query()->find($key);

        return $setting ? ($setting->value['v'] ?? $default) : $default;
    }

    public static function putValue(string $key, mixed $value): void
    {
        self::query()->updateOrCreate(['key' => $key], ['value' => ['v' => $value]]);
    }

    public static function lookbackRounds(): int
    {
        return (int) self::getValue('lookback_rounds', config('lab.defaults.lookback_rounds'));
    }

    public static function displayTimezone(): string
    {
        return (string) self::getValue('display_timezone', config('lab.display_timezone'));
    }
}
