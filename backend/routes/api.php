<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FeedIngestController;
use App\Http\Controllers\Api\ForecastController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\RuleController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StreamController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.')->group(function () {
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('auth/register', [AuthController::class, 'register'])->name('auth.register');
        Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
    });

    /*
    | Public by necessity, each protected another way:
    | - the OAuth callback is opened by the operator in the system browser and is verified by its
    |   one-time state value;
    | - pushed feed events are verified by an HMAC signature with the server-side ingest secret.
    */
    Route::get('platforms/{platform}/oauth/callback', [PlatformController::class, 'callback'])->name('platforms.callback');
    Route::post('feeds/{platform}/events', [FeedIngestController::class, 'store'])
        ->middleware('throttle:600,1')
        ->name('feeds.ingest');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::get('platforms', [PlatformController::class, 'index'])->name('platforms.index');

        Route::get('streams/{stream}/live', [StreamController::class, 'live'])->name('streams.live');
        Route::get('streams/{stream}/rounds', [StreamController::class, 'rounds'])->name('streams.rounds');
        Route::get('streams/{stream}/observations', [StreamController::class, 'observations'])->name('streams.observations');
        Route::get('streams/{stream}/performance', [StreamController::class, 'performance'])->name('streams.performance');
        Route::get('streams/{stream}/estimates', [StreamController::class, 'estimates'])->name('streams.estimates');
        Route::get('streams/{stream}/event-timing', [StreamController::class, 'eventTiming'])->name('streams.event-timing');
        Route::get('streams/{stream}/forecasts', [ForecastController::class, 'index'])->name('streams.forecasts');
        Route::get('forecasts/{forecast}', [ForecastController::class, 'show'])->name('forecasts.show');

        Route::get('rules', [RuleController::class, 'index'])->name('rules.index');
        Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');

        Route::middleware('can:administer-lab')->group(function () {
            Route::post('platforms/{platform}/connect', [PlatformController::class, 'connect'])->name('platforms.connect');
            Route::post('platforms/{platform}/disconnect', [PlatformController::class, 'disconnect'])->name('platforms.disconnect');
            Route::post('rules/{code}/versions', [RuleController::class, 'storeVersion'])->name('rules.versions.store');
            Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
            Route::post('imports/rounds', [ImportController::class, 'store'])->name('imports.rounds.store');
        });
    });
});
