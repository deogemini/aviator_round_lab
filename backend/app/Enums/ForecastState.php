<?php

namespace App\Enums;

enum ForecastState: string
{
    case Pending = 'pending';
    case Hit = 'hit';
    case Miss = 'miss';
    case Unscored = 'unscored';
}
