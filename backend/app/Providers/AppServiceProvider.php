<?php

namespace App\Providers;

use App\Feeds\PlatformRegistry;
use App\Forecasting\RuleEngine;
use App\Forecasting\RuleRegistry;
use App\Models\User;
use App\Support\Database\MillisecondPostgresConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Connection::resolverFor('pgsql', fn ($pdo, $database, $prefix, $config) => new MillisecondPostgresConnection($pdo, $database, $prefix, $config));

        $this->app->singleton(RuleRegistry::class);
        $this->app->singleton(PlatformRegistry::class);
        $this->app->singleton(RuleEngine::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('administer-lab', fn (User $user): bool => (bool) $user->is_admin);
    }
}
