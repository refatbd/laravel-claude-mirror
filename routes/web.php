<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeApiProxyController;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeBrowserProxyController;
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
$ucPrefix = trim((string) config('claude-mirror.artifacts.usercontent_prefix', '__claude_usercontent'), '/');
$framePrefix = trim((string) config('claude-mirror.artifacts.frame_prefix', '__claude_frame'), '/');

$statelessSkip = [
    StartSession::class,
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    ShareErrorsFromSession::class,
    VerifyCsrfToken::class,
];

$registerRoutes = static function () use (
    $apiPrefix,
    $edgeApiPrefix,
    $nextPrefix,
    $assetsPrefix,
    $browserPrefix,
    $ucPrefix,
    $framePrefix,
    $statelessSkip
): void {
    Route::any('/__claude_noop/{path?}', [ClaudeBrowserProxyController::class, 'noop'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    if (config('claude-mirror.features.api_proxy', true)) {
        $apiMiddleware = (array) config('claude-mirror.routes.api_middleware', []);

        Route::middleware($apiMiddleware)->withoutMiddleware([VerifyCsrfToken::class])->group(function () use ($apiPrefix, $edgeApiPrefix): void {
            Route::any('/' . $edgeApiPrefix . '/{path?}', [ClaudeApiProxyController::class, 'proxyEdgeApi'])
                ->where('path', '.*');
            Route::any('/' . $apiPrefix . '/{path?}', [ClaudeApiProxyController::class, 'proxyApi'])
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
        Route::middleware($webMiddleware)->withoutMiddleware([VerifyCsrfToken::class])->group(function () use ($browserPrefix): void {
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
