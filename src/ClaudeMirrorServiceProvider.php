<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\ServiceProvider;
use Refatbd\LaravelClaudeMirror\Controllers\AdminController;
use Refatbd\LaravelClaudeMirror\Commands\AddTokenCommand;
use Refatbd\LaravelClaudeMirror\Commands\HealthCheckCommand;
use Refatbd\LaravelClaudeMirror\Commands\InstallCommand;
use Refatbd\LaravelClaudeMirror\Commands\ListTokensCommand;
use Refatbd\LaravelClaudeMirror\Commands\ProbeTokensCommand;
use Refatbd\LaravelClaudeMirror\Commands\ServerSetupCommand;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTokenPoolInterface;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Http\Middleware\AuthorizeAdmin;
use Refatbd\LaravelClaudeMirror\Http\Middleware\PrepareClaudeMirrorRuntime;
use Refatbd\LaravelClaudeMirror\Http\Middleware\ProtectControlEndpoints;
use Refatbd\LaravelClaudeMirror\Http\Middleware\ValidateApiKey;
use Refatbd\LaravelClaudeMirror\Services\ClaudeBrowserPatchManager;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeGatewayService;
use Refatbd\LaravelClaudeMirror\Services\ClaudeModelCatalog;
use Refatbd\LaravelClaudeMirror\Services\ClaudeStreamObserver;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenInputParser;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\ClaudeUrlRewriter;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Services\Transport\GuzzleTransport;
use Refatbd\LaravelClaudeMirror\Services\Transport\SidecarTransport;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportManager;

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
        $this->app->singleton(TransportManager::class, fn ($app) => new TransportManager(
            $app->make(GuzzleTransport::class),
            $app->make(SidecarTransport::class)
        ));

        $this->app->bind(ClaudeTransportInterface::class, fn ($app) => $app->make(TransportManager::class));

        $this->app->bind(ClaudeClient::class, fn ($app) => new ClaudeClient(
            $app->make(ClaudeTransportInterface::class),
            $app->make(MirrorCache::class)
        ));

        $this->app->singleton(ClaudeTokenPoolManager::class, fn ($app) => new ClaudeTokenPoolManager(
            $app->make(ClaudeTokenInputParser::class),
            $app->make(FailureTracker::class),
            $app->make(MirrorCache::class)
        ));
        $this->app->singleton(ClaudeTokenPoolInterface::class, fn ($app) => $app->make(ClaudeTokenPoolManager::class));
        $this->app->singleton(ClaudeUrlRewriter::class, fn () => new ClaudeUrlRewriter());
        $this->app->singleton(ClaudeBrowserPatchManager::class, fn ($app) => new ClaudeBrowserPatchManager(
            $app->make(ClaudeUrlRewriter::class)
        ));
        // Bind non-singleton so persistent Octane/FrankenPHP workers never reuse SSE state across requests.
        $this->app->bind(ClaudeStreamObserver::class, fn () => new ClaudeStreamObserver());

        $this->app->bind(ClaudeModelCatalog::class, fn ($app) => new ClaudeModelCatalog(
            null,
            null,
            $app->make(MirrorCache::class)
        ));

        $this->app->bind(ClaudeGatewayService::class, fn ($app) => new ClaudeGatewayService(
            $app->make(ClaudeTokenPoolManager::class),
            null,
            null,
            null,
            $app->make(FailureTracker::class),
            $app->make(SecurityService::class),
            $app->make(ClaudeUrlRewriter::class)
        ));
    }

    public function boot(): void
    {
        try {
            $this->app->make(DynamicConfigService::class)->ensureApplied();
        } catch (\Throwable) {
        }

        $unencryptedCookies = [
            SecurityService::AFFINITY_COOKIE,
            SecurityService::ADMIN_COOKIE,
            SecurityService::CONTROL_COOKIE_NAME,
            AdminController::FLASH_COOKIE,
        ];
        if (method_exists(EncryptCookies::class, 'except')) {
            EncryptCookies::except($unencryptedCookies);
        }
        $this->app->afterResolving(EncryptCookies::class, static function (EncryptCookies $middleware) use ($unencryptedCookies): void {
            $middleware->disableFor($unencryptedCookies);
        });

        if ($this->app->bound('router')) {
            $router = $this->app->make('router');
            $router->aliasMiddleware('claude-mirror.admin', AuthorizeAdmin::class);
            $router->aliasMiddleware('claude-mirror.runtime', PrepareClaudeMirrorRuntime::class);
            $router->aliasMiddleware('claude-mirror.api_key', ValidateApiKey::class);
            $router->aliasMiddleware('claude-mirror.control', ProtectControlEndpoints::class);
        }

        if (ClaudeMirror::$registersRoutes) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        }

        if (ClaudeMirror::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/claude-mirror.php' => config_path('claude-mirror.php'),
            ], 'claude-mirror-config');

            $this->publishes([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'claude-mirror-migrations');

            $this->publishes([
                __DIR__ . '/../resources/deploy' => base_path('deploy/claude-mirror'),
            ], 'claude-mirror-deploy');

            $this->commands([
                InstallCommand::class,
                AddTokenCommand::class,
                ListTokensCommand::class,
                HealthCheckCommand::class,
                ProbeTokensCommand::class,
                ServerSetupCommand::class,
            ]);
        }
    }
}
