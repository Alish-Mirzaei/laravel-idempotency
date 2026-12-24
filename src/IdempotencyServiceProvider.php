<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

class IdempotencyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/idempotency.php', 'idempotency');
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('idempotent', EnsureIdempotency::class);
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([PruneCommand::class]);
            $this->publishes([__DIR__.'/../config/idempotency.php' => config_path('idempotency.php')], 'idempotency-config');
        }
    }
}
