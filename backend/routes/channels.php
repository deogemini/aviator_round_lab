<?php

use App\Models\Stream;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
| Stream updates are private: any signed-in lab user may subscribe to an existing stream.
| The app authorises with its Sanctum bearer token at POST /api/broadcasting/auth.
*/
Broadcast::channel('lab.stream.{streamId}', function (User $user, int $streamId): bool {
    return Stream::query()->whereKey($streamId)->exists();
}, ['guards' => ['sanctum']]);
