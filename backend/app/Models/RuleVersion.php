<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An immutable, frozen parameter set for one rule. Parameter changes create a new version.
 */
class RuleVersion extends LabModel
{
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'enabled' => 'boolean',
            'effective_from' => 'immutable_datetime',
            'effective_until' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }

    public function forecasts(): HasMany
    {
        return $this->hasMany(Forecast::class);
    }
}
