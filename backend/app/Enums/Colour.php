<?php

namespace App\Enums;

use App\Support\Multiplier;

enum Colour: string
{
    case Blue = 'blue';
    case Purple = 'purple';
    case Pink = 'pink';

    /**
     * Classify a displayed multiplier using decimal comparison only.
     * Blue 1.00–1.99, Purple 2.00–9.99, Pink 10.00 and above.
     */
    public static function fromMultiplier(string $multiplier): self
    {
        $value = Multiplier::normalize($multiplier);

        if (bccomp($value, '10.00', 2) >= 0) {
            return self::Pink;
        }

        if (bccomp($value, '2.00', 2) >= 0) {
            return self::Purple;
        }

        return self::Blue;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
