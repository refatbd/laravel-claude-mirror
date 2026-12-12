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
use Refatbd\LaravelClaudeMirror\Controllers\ApiDocsController;
use Refatbd\LaravelClaudeMirror\Controllers\ApiGatewayController;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeApiProxyController;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeBrowserProxyController;
use Refatbd\LaravelClaudeMirror\Controllers\ClaudeVoiceRelayController;
use Refatbd\LaravelClaudeMirror\Controllers\HelpController;
use Refatbd\LaravelClaudeMirror\Controllers\PlaygroundController;
use Refatbd\LaravelClaudeMirror\Http\Middleware\AuthorizeAdmin;
use Refatbd\LaravelClaudeMirror\Http\Middleware\PrepareClaudeMirrorRuntime;
use Refatbd\LaravelClaudeMirror\Http\Middleware\PreserveClaudeProxyRequest;
use Refatbd\LaravelClaudeMirror\Http\Middleware\ProtectControlEndpoints;
use Refatbd\LaravelClaudeMirror\Http\Middleware\ValidateApiKey;

if (!ClaudeMirror::$registersRoutes || !config('claude-mirror.enabled', true)) {
    return;
}

$domain = trim((string) config('claude-mirror.routes.domain', ''));
$apiPrefix = trim((string) config('claude-mirror.routes.api_prefix', 'api'), '/');
$edgeApiPrefix = trim((string) config('claude-mirror.routes.edge_api_prefix', 'edge-api'), '/');
$openaiPrefix = trim((string) config('claude-mirror.routes.openai_prefix', 'v1'), '/');
$nextPrefix = trim((string) config('claude-mirror.routes.next_prefix', '_next'), '/');
$assetsPrefix = trim((string) config('claude-mirror.routes.assets_prefix', 'assets'), '/');
$browserPrefix = trim((string) config('claude-mirror.routes.browser_prefix', ''), '/');
$adminPrefix = trim((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), '/');
$playgroundPrefix = trim((string) config('claude-mirror.routes.playground_prefix', 'claude-mirror/playground'), '/');
$docsPrefix = trim((string) config('claude-mirror.routes.docs_prefix', 'claude-mirror'), '/');
$helpPrefix = trim((string) config('claude-mirror.routes.help_prefix', 'claude-mirror/help'), '/');
$mirrorApiPrefix = trim((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), '/');
$healthPath = trim((string) config('claude-mirror.routes.health_path', 'claude-mirror/health'), '/');
$diagPath = trim((string) config('claude-mirror.routes.diagnostics_path', 'claude-mirror/diagnostics'), '/');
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
    $openaiPrefix,
    $nextPrefix,
    $assetsPrefix,
    $browserPrefix,
    $adminPrefix,
    $playgroundPrefix,
    $docsPrefix,
    $helpPrefix,
    $mirrorApiPrefix,
    $healthPath,
    $diagPath,
    $ucPrefix,
    $framePrefix,
    $csrfMiddleware,
    $statelessSkip
): void {
    if (config('claude-mirror.features.health', true)) {
        Route::get('/' . $healthPath, [AdminController::class, 'health'])
            ->withoutMiddleware($statelessSkip);
    }

    if (config('claude-mirror.features.playground', true) && $playgroundPrefix !== '') {
        $webMiddleware = (array) config('claude-mirror.routes.web_middleware', []);
        Route::get('/' . $playgroundPrefix, [PlaygroundController::class, 'index'])
            ->middleware(array_merge($webMiddleware, [AuthorizeAdmin::class]))
            ->name('claude-mirror.playground.index');
    }

    if (config('claude-mirror.features.help', true) && $helpPrefix !== '') {
        $webMiddleware = (array) config('claude-mirror.routes.web_middleware', []);
        Route::get('/' . $helpPrefix, [HelpController::class, 'index'])
            ->middleware($webMiddleware)
            ->name('claude-mirror.help.index');
    }

    if (config('claude-mirror.features.docs', true)) {
        $webMiddleware = (array) config('claude-mirror.routes.web_middleware', []);
        $docsBase = $docsPrefix !== '' ? ('/' . $docsPrefix) : '';
        Route::middleware($webMiddleware)->withoutMiddleware($statelessSkip)->group(function () use ($docsBase): void {
            Route::get($docsBase . '/openapi', [ApiDocsController::class, 'openapi'])->name('claude-mirror.openapi');
            Route::get($docsBase . '/api-docs', [ApiDocsController::class, 'ui'])->name('claude-mirror.api-docs');
            Route::get($docsBase . '/api-docs/{file}', [ApiDocsController::class, 'asset'])
                ->where('file', '[A-Za-z0-9._-]+');
        });
    }

    if (config('claude-mirror.features.admin', true)) {
        $adminMiddleware = (array) config('claude-mirror.routes.admin_middleware', []);

        if ($adminPrefix !== 'claude-mirror') {
            Route::get('/claude-mirror', static fn () => redirect('/' . $adminPrefix));
        }

        Route::middleware(array_merge($adminMiddleware, [AuthorizeAdmin::class, ProtectControlEndpoints::class]))
            ->withoutMiddleware($statelessSkip)
            ->group(function () use ($diagPath): void {
                Route::get('/' . $diagPath, [AdminController::class, 'diagnostics']);
            });

        Route::prefix('/' . $adminPrefix)->middleware($adminMiddleware)->group(function (): void {
            Route::get('/login', [AdminController::class, 'showLogin']);
            Route::post('/login', [AdminController::class, 'login']);
            Route::post('/logout', [AdminController::class, 'logout']);

            Route::middleware([AuthorizeAdmin::class])->group(function (): void {
                Route::get('/', [AdminController::class, 'index'])->name('claude-mirror.admin.index');
                Route::post('/tokens', [AdminController::class, 'storeToken']);
                Route::post('/tokens/reset-counters', [AdminController::class, 'resetCounters']);
                Route::post('/tokens/{id}/test', [AdminController::class, 'testToken'])->whereNumber('id');
                Route::post('/tokens/{id}/update', [AdminController::class, 'updateToken'])->whereNumber('id');
                Route::post('/tokens/{id}/org', [AdminController::class, 'switchOrg'])->whereNumber('id');
                Route::delete('/tokens/{id}', [AdminController::class, 'deleteToken'])->whereNumber('id');
                Route::post('/settings', [AdminController::class, 'saveSettings']);
                Route::post('/runtime/reset', [AdminController::class, 'resetRuntime']);
                Route::post('/runtime/test-redis', [AdminController::class, 'testRedis']);
                Route::post('/failures/clear', [AdminController::class, 'clearFailures']);
                Route::get('/api/stats', [AdminController::class, 'stats'])->middleware([ProtectControlEndpoints::class]);
            });
        });

        if (config('claude-mirror.features.root_aliases', false)) {
            if ($adminPrefix !== 'admin') {
                Route::get('/admin', static fn () => redirect('/' . $adminPrefix));
            }
            if ($playgroundPrefix !== 'playground') {
                Route::get('/playground', static fn () => redirect('/' . $playgroundPrefix));
            }
            if ($helpPrefix !== 'help') {
                Route::get('/help', static fn () => redirect('/' . $helpPrefix));
            }
        }
    }

    Route::any('/__claude_noop/{path?}', [ClaudeBrowserProxyController::class, 'noop'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    Route::post('/__claude_diag', [ClaudeBrowserProxyController::class, 'diag'])
        ->withoutMiddleware($statelessSkip);

    Route::any('/__claude_assets_proxy/{path?}', [ClaudeBrowserProxyController::class, 'assetsProxy'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    Route::any('/__claude_a/{path?}', [ClaudeBrowserProxyController::class, 'aClaude'])
        ->where('path', '.*')
        ->withoutMiddleware($statelessSkip);

    if (config('claude-mirror.features.openai_api', true) && $openaiPrefix !== '') {
        $apiMiddleware = (array) config('claude-mirror.routes.api_middleware', []);

        Route::prefix('/' . $openaiPrefix)->middleware($apiMiddleware)->withoutMiddleware($statelessSkip)->group(function (): void {
            Route::get('/models', [ApiGatewayController::class, 'models'])->middleware([ValidateApiKey::class]);
            Route::post('/messages', [ApiGatewayController::class, 'messages'])->middleware([ValidateApiKey::class]);
            Route::post('/chat/completions', [ApiGatewayController::class, 'chatCompletions'])->middleware([ValidateApiKey::class]);
            Route::get('/capabilities', [ApiGatewayController::class, 'capabilities']);
            Route::options('/{any?}', static fn () => response('', 204))->where('any', '.*');
        });
    }

    if (config('claude-mirror.features.mirror_api', true) && $mirrorApiPrefix !== '') {
        $apiMiddleware = (array) config('claude-mirror.routes.api_middleware', []);

        Route::prefix('/' . $mirrorApiPrefix)
            ->middleware(array_merge($apiMiddleware, [ProtectControlEndpoints::class]))
            ->withoutMiddleware($statelessSkip)
            ->group(function (): void {
                Route::get('/models', [ApiGatewayController::class, 'nativeModels']);
                Route::get('/conversations', [ApiGatewayController::class, 'conversations']);
                Route::get('/conversations/search', [ApiGatewayController::class, 'searchConversations']);
                Route::get('/conversations/{id}', [ApiGatewayController::class, 'showConversation']);
                Route::delete('/conversations/{id}', [ApiGatewayController::class, 'deleteConversation']);
                Route::get('/conversations/{id}/export', [ApiGatewayController::class, 'exportConversation']);
                Route::post('/files', [ApiGatewayController::class, 'uploadFile']);
                Route::get('/session', [AdminController::class, 'getSession'])->middleware([AuthorizeAdmin::class]);
                Route::post('/session', [AdminController::class, 'postSession'])->middleware([AuthorizeAdmin::class]);
                Route::delete('/session', [AdminController::class, 'deleteSession'])->middleware([AuthorizeAdmin::class]);
                Route::get('/settings/runtime', [AdminController::class, 'getRuntimeSettings'])->middleware([AuthorizeAdmin::class]);
                Route::put('/settings/runtime', [AdminController::class, 'putRuntimeSettings'])->middleware([AuthorizeAdmin::class]);
                Route::delete('/settings/runtime', [AdminController::class, 'resetRuntimeSettings'])->middleware([AuthorizeAdmin::class]);
            });
    }

    if (config('claude-mirror.features.api_proxy', true)) {
        $apiMiddleware = [...(array) config('claude-mirror.routes.api_middleware', []), PreserveClaudeProxyRequest::class];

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
        $webMiddleware = [...(array) config('claude-mirror.routes.web_middleware', []), PreserveClaudeProxyRequest::class];

        Route::get('/__claude_voice_authorize', [ClaudeVoiceRelayController::class, 'authorize'])
            ->middleware($webMiddleware);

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
                ->middleware([PreserveClaudeProxyRequest::class])
                ->withoutMiddleware($statelessSkip);
        }

        // Catch-all Claude Web UI proxy (/, /new, /chat/{id}, /project/{id}, /artifacts, /settings)
        Route::middleware($webMiddleware)->withoutMiddleware($csrfMiddleware)->group(function () use ($browserPrefix): void {
            $pattern = $browserPrefix !== '' ? '/' . $browserPrefix . '/{path?}' : '/{path?}';
            Route::any($pattern, [ClaudeBrowserProxyController::class, 'proxy'])
                ->where('path', '.*')
                ->fallback();
        });
    }
};

$outer = Route::middleware([PrepareClaudeMirrorRuntime::class]);
if ($domain !== '') {
    $outer->domain($domain);
}
$outer->group($registerRoutes);
