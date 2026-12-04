<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror;

use Illuminate\Support\ServiceProvider;

class ClaudeMirrorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/claude-mirror.php', 'claude-mirror');
        $this->app->singleton(ClaudeMirror::class, fn () => new ClaudeMirror());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/claude-mirror.php' => config_path('claude-mirror.php'),
            ], 'claude-mirror-config');

            $this->publishes([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'claude-mirror-migrations');

            if (ClaudeMirror::$runsMigrations) {
                $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
            }
        }
    }
}
