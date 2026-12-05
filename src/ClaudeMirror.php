<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror;

/**
 * Central SaaS hook registry and configuration surface for Refatbd\LaravelClaudeMirror.
 * Mirrors the static hook contract of Refatbd\LaravelChatGptMirror\Mirror for seamless UniGPT integration.
 */
class ClaudeMirror
{
    public static bool $runsMigrations = true;

    public static bool $registersRoutes = true;

    /** @var (callable(\Illuminate\Http\Request): bool)|null */
    protected static $adminAuthorizer = null;

    /** @var (callable(string, \Illuminate\Http\Request): mixed)|null */
    protected static $apiKeyAuthenticator = null;

    /** @var (callable(\Illuminate\Http\Request): ?bool)|null */
    protected static $proxyRequestGuard = null;

    /** @var (callable(\Illuminate\Http\Request): mixed)|null */
    protected static $webContextResolver = null;

    /** @var (callable(array, \Illuminate\Http\Request, mixed, array): array)|null */
    protected static $browserSessionCustomizer = null;

    /** @var (callable(\Illuminate\Http\Request, string, array): mixed)|null */
    protected static $backendRequestInterceptor = null;

    /** @var (callable(string, array, \Illuminate\Http\Request, string, array): void)|null */
    protected static $backendStreamObserver = null;

    /** @var (callable(\Symfony\Component\HttpFoundation\Response, \Illuminate\Http\Request, string, array): \Symfony\Component\HttpFoundation\Response)|null */
    protected static $backendResponseFilter = null;

    /** @var (callable(string, \Illuminate\Http\Request, array): string)|null */
    protected static $browserHtmlInjector = null;

    /** @var (callable(array, \Illuminate\Http\Request, array): array)|null */
    protected static $browserResponseHeadersFilter = null;

    public static function ignoreMigrations(): void
    {
        static::$runsMigrations = false;
    }

    public static function useMigrations(): void
    {
        static::$runsMigrations = true;
    }

    public static function ignoreRoutes(): void
    {
        static::$registersRoutes = false;
    }

    public static function useRoutes(): void
    {
        static::$registersRoutes = true;
    }

    public static function authorizeAdminUsing(?callable $callback): void
    {
        static::$adminAuthorizer = $callback;
    }

    public static function resolveAdminAuthorizer(): ?callable
    {
        return static::$adminAuthorizer;
    }

    public static function authenticateApiKeyUsing(?callable $callback): void
    {
        static::$apiKeyAuthenticator = $callback;
    }

    public static function resolveApiKeyAuthenticator(): ?callable
    {
        return static::$apiKeyAuthenticator;
    }

    public static function shouldProxyRequestUsing(?callable $callback): void
    {
        static::$proxyRequestGuard = $callback;
    }

    public static function resolveProxyRequestGuard(): ?callable
    {
        return static::$proxyRequestGuard;
    }

    public static function resolveWebContextUsing(?callable $callback): void
    {
        static::$webContextResolver = $callback;
    }

    public static function resolveWebContextResolver(): ?callable
    {
        return static::$webContextResolver;
    }

    public static function customizeBrowserSessionUsing(?callable $callback): void
    {
        static::$browserSessionCustomizer = $callback;
    }

    public static function resolveBrowserSessionCustomizer(): ?callable
    {
        return static::$browserSessionCustomizer;
    }

    public static function interceptBackendRequestUsing(?callable $callback): void
    {
        static::$backendRequestInterceptor = $callback;
    }

    public static function resolveBackendRequestInterceptor(): ?callable
    {
        return static::$backendRequestInterceptor;
    }

    public static function observeBackendStreamUsing(?callable $callback): void
    {
        static::$backendStreamObserver = $callback;
    }

    public static function resolveBackendStreamObserver(): ?callable
    {
        return static::$backendStreamObserver;
    }

    public static function filterBackendResponseUsing(?callable $callback): void
    {
        static::$backendResponseFilter = $callback;
    }

    public static function resolveBackendResponseFilter(): ?callable
    {
        return static::$backendResponseFilter;
    }

    public static function injectBrowserHtmlUsing(?callable $callback): void
    {
        static::$browserHtmlInjector = $callback;
    }

    public static function resolveBrowserHtmlInjector(): ?callable
    {
        return static::$browserHtmlInjector;
    }

    public static function filterBrowserResponseHeadersUsing(?callable $callback): void
    {
        static::$browserResponseHeadersFilter = $callback;
    }

    public static function resolveBrowserResponseHeadersFilter(): ?callable
    {
        return static::$browserResponseHeadersFilter;
    }

    public static function resetHooks(): void
    {
        static::$runsMigrations = true;
        static::$registersRoutes = true;
        static::$adminAuthorizer = null;
        static::$proxyRequestGuard = null;
        static::$webContextResolver = null;
        static::$browserSessionCustomizer = null;
        static::$backendRequestInterceptor = null;
        static::$backendStreamObserver = null;
        static::$backendResponseFilter = null;
        static::$browserHtmlInjector = null;
        static::$browserResponseHeadersFilter = null;
    }
}
