<?php

namespace App\Enums;

enum FeedEventType: string
{
    case RoundStarted = 'round_started';
    case RoundTick = 'round_tick';
    case RoundEnded = 'round_ended';
    case Heartbeat = 'heartbeat';
}
