<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForecastTrigger extends LabModel
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['triggered_at' => 'immutable_datetime'];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }
}
