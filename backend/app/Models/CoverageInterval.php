<?php

namespace App\Models;

class CoverageInterval extends LabModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }
}
