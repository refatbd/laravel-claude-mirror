<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Controllers\AdminController;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeApiProxyController;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeBrowserProxyController;
use Refatbd\LaravelClaudeMirror\Http\Middleware\AuthorizeAdmin;
use Refatbd\LaravelClaudeMirror\Http\Middleware\PrepareClaudeMirrorRuntime;

if (!ClaudeMirror::$registersRoutes || !config('claude-mirror.enabled', true)) {
    return;
}

$domain = trim((string) config('claude-mirror.routes.domain', ''));
$apiPrefix = trim((string) config('claude-mirror.routes.api_prefix', 'api'), '/');
$edgeApiPrefix = trim((string) config('claude-mirror.routes.edge_api_prefix', 'edge-api'), '/');
$nextPrefix = trim((string) config('claude-mirror.routes.next_prefix', '_next'), '/');
$assetsPrefix = trim((string) config('claude-mirror.routes.assets_prefix', 'assets'), '/');
$browserPrefix = trim((string) config('claude-mirror.routes.browser_prefix', ''), '/');
$adminPrefix = trim((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), '/');
$healthPath = trim((string) config('claude-mirror.routes.health_path', 'claude-mirror/health'), '/');
$ucPrefix = trim((string) config('claude-mirror.artifacts.usercontent_prefix', '__claude_usercontent'), '/');
$framePrefix = trim((string) config('claude-mirror.artifacts.frame_prefix', '__claude_frame'), '/');

$csrfMiddleware = array_values(array_filter([
    VerifyCsrfToken::class,
    class_exists(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
        ? \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class
        : null,
    class_exists(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
        ? \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class
        : null,
]));

$statelessSkip = array_merge([
    StartSession::class,
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    ShareErrorsFromSession::class,
], $csrfMiddleware);

$registerRoutes = static function () use (
    $apiPrefix,
    $edgeApiPrefix,
    $nextPrefix,
    $assetsPrefix,
    $browserPrefix,
    $adminPrefix,
    $healthPath,
    $ucPrefix,
    $framePrefix,
    $csrfMiddleware,
    $statelessSkip
): void {
    if (config('claude-mirror.features.health', true)) {
        Route::get('/' . $healthPath, [AdminController::class, 'health'])
            ->withoutMiddleware($statelessSkip);
    }

    if (config('claude-mirror.features.admin', true)) {
        $adminMiddleware = (array) config('claude-mirror.routes.admin_middleware', []);

        Route::prefix('/' . $adminPrefix)->middleware($adminMiddleware)->group(function (): void {
            Route::get('/login', [AdminController::class, 'showLogin']);
            Route::post('/login', [AdminController::class, 'login']);
            Route::post('/logout', [AdminController::class, 'logout']);

            Route::middleware([AuthorizeAdmin::class])->group(function (): void {
                Route::get('/', [AdminController::class, 'index']);
                Route::post('/tokens', [AdminController::class, 'storeToken']);
                Route::post('/tokens/{id}/test', [AdminController::class, 'testToken'])->whereNumber('id');
                Route::post('/tokens/{id}/org', [AdminController::class, 'switchOrg'])->whereNumber('id');
                Route::delete('/tokens/{id}', [AdminController::class, 'deleteToken'])->whereNumber('id');
                Route::post('/settings', [AdminController::class, 'saveSettings']);
                Route::post('/failures/clear', [AdminController::class, 'clearFailures']);
            });
        });
    }

    Route::any('/__claude_noop/{path?}', [ClaudeBrowserProxyController::class, 'noop'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    Route::any('/__claude_assets_proxy/{path?}', [ClaudeBrowserProxyController::class, 'assetsProxy'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    Route::any('/__claude_a/{path?}', [ClaudeBrowserProxyController::class, 'aClaude'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    if (config('claude-mirror.features.api_proxy', true)) {
        $apiMiddleware = (array) config('claude-mirror.routes.api_middleware', []);

        Route::middleware($apiMiddleware)->withoutMiddleware($csrfMiddleware)->group(function () use ($apiPrefix, $edgeApiPrefix): void {
            Route::any('/' . $edgeApiPrefix . '/{path?}', [ClaudeApiProxyController::class, 'proxyEdgeApi'])
                ->where('path', '.*');
            Route::any('/' . $apiPrefix . '/{path?}', [ClaudeApiProxyController::class, 'proxyApi'])
                ->where('path', '.*');
            Route::any('/v1/{path?}', [ClaudeApiProxyController::class, 'proxyV1'])
                ->where('path', '.*');
            Route::any('/claudeai-rpc/{path?}', [ClaudeApiProxyController::class, 'proxyClaudeRpc'])
                ->where('path', '.*');
        });
    }

    if (config('claude-mirror.features.web_proxy', true)) {
        $webMiddleware = (array) config('claude-mirror.routes.web_middleware', []);

        // Subpath Artifact origins
        Route::middleware($webMiddleware)->withoutMiddleware($statelessSkip)->group(function () use ($ucPrefix, $framePrefix): void {
            Route::any('/' . $ucPrefix . '/{path?}', [ClaudeBrowserProxyController::class, 'usercontent'])
                ->where('path', '.*');
            Route::any('/' . $framePrefix . '/{frameId}/{path?}', [ClaudeBrowserProxyController::class, 'frame'])
                ->where(['frameId' => '[^/]+', 'path' => '.*']);
        });

        // Static assets fast-path
        foreach (array_unique([$nextPrefix, $assetsPrefix, 'images', 'fonts', 'cdn']) as $staticPrefix) {
            if ($staticPrefix === '') {
                continue;
            }
            Route::any('/' . $staticPrefix . '/{path?}', [ClaudeBrowserProxyController::class, 'proxy'])
                ->where('path', '.*')
                ->withoutMiddleware($statelessSkip);
        }

        // Catch-all Claude Web UI proxy (/, /new, /chat/{id}, /project/{id}, /artifacts, /settings)
        Route::middleware($webMiddleware)->withoutMiddleware($csrfMiddleware)->group(function () use ($browserPrefix): void {
            $pattern = $browserPrefix !== '' ? '/' . $browserPrefix . '/{path?}' : '/{path?}';
            Route::any($pattern, [ClaudeBrowserProxyController::class, 'proxy'])
                ->where('path', '.*');
        });
    }
};

$outer = Route::middleware([PrepareClaudeMirrorRuntime::class]);
if ($domain !== '') {
    $outer->domain($domain);
}
$outer->group($registerRoutes);
