<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror;

use Illuminate\Support\ServiceProvider;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTokenPoolInterface;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenInputParser;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Services\Transport\GuzzleTransport;
use Refatbd\LaravelClaudeMirror\Services\Transport\SidecarTransport;

class ClaudeMirrorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/claude-mirror.php', 'claude-mirror');
        $this->app->singleton(ClaudeMirror::class, fn () => new ClaudeMirror());
        $this->app->singleton(DynamicConfigService::class, fn () => new DynamicConfigService());
        $this->app->singleton(MirrorCache::class, fn () => new MirrorCache());
        $this->app->singleton(FailureTracker::class, fn ($app) => new FailureTracker(
            $app->make(MirrorCache::class)
        ));
        $this->app->singleton(SecurityService::class, fn () => new SecurityService());
        $this->app->singleton(ClaudeTokenInputParser::class, fn () => new ClaudeTokenInputParser());
        $this->app->singleton(GuzzleTransport::class, fn () => new GuzzleTransport());
        $this->app->singleton(SidecarTransport::class, fn () => new SidecarTransport());

        $this->app->bind(ClaudeTransportInterface::class, function ($app): ClaudeTransportInterface {
            $driver = strtolower(trim((string) config('claude-mirror.transport.driver', 'guzzle')));
            return $driver === 'sidecar'
                ? $app->make(SidecarTransport::class)
                : $app->make(GuzzleTransport::class);
        });

        $this->app->bind(ClaudeClient::class, fn ($app) => new ClaudeClient(
            $app->make(ClaudeTransportInterface::class)
        ));

        $this->app->singleton(ClaudeTokenPoolManager::class, fn ($app) => new ClaudeTokenPoolManager(
            $app->make(ClaudeTokenInputParser::class),
            $app->make(FailureTracker::class),
            $app->make(MirrorCache::class)
        ));
        $this->app->singleton(ClaudeTokenPoolInterface::class, fn ($app) => $app->make(ClaudeTokenPoolManager::class));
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
