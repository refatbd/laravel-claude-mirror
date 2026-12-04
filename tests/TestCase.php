<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\ClaudeMirrorServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->resetClaudeMirrorHooks();
    }

    protected function tearDown(): void
    {
        $this->resetClaudeMirrorHooks();
        parent::tearDown();
    }

    protected function resetClaudeMirrorHooks(): void
    {
        ClaudeMirror::useMigrations();
        ClaudeMirror::useRoutes();
        ClaudeMirror::authorizeAdminUsing(null);
        ClaudeMirror::shouldProxyRequestUsing(null);
        ClaudeMirror::resolveWebContextUsing(null);
        ClaudeMirror::customizeBrowserSessionUsing(null);
        ClaudeMirror::interceptBackendRequestUsing(null);
        ClaudeMirror::observeBackendStreamUsing(null);
        ClaudeMirror::filterBackendResponseUsing(null);
        ClaudeMirror::injectBrowserHtmlUsing(null);
        ClaudeMirror::filterBrowserResponseHeadersUsing(null);
    }

    protected function getPackageProviders($app): array
    {
        return [
            ClaudeMirrorServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:yk26u08k1fTz8P5b4/oN+Y7qFw4R8e9k1fTz8P5b4/o=');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('claude-mirror.pool.strategy', 'least_busy');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }
}
