<?php

namespace App\Enums;

enum DataSource: string
{
    case Demo = 'demo';
    case Replay = 'replay';
    case Live = 'live';
}
