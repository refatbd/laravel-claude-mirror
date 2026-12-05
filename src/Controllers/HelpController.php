<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders the searchable Help, Architecture, SDK Examples, and Configuration Guide
 * at /claude-mirror/help with live runtime awareness and zero secret disclosure.
 */
class HelpController extends Controller
{
    public function __construct(
        protected ClaudeTokenPoolManager $pool,
        protected SecurityService $security,
        protected MirrorCache $cache,
        protected DynamicConfigService $dynamicConfig
    ) {}

    public function index(Request $request): Response
    {
        $this->dynamicConfig->ensureApplied();

        $originUrl = $this->security->resolveOrigin($request);
        $basePath = $this->security->resolveBasePath($request);
        $baseUrl = $this->security->resolveBaseUrl($request);
        $sub = $basePath !== '' ? '/' . trim($basePath, '/') : '';
        $clean = static fn (string $val, string $fallback): string => '/' . (trim($val, '/') !== '' ? trim($val, '/') : $fallback);

        $docsRaw = trim((string) config('claude-mirror.routes.docs_prefix', 'claude-mirror'), '/');
        $docsBase = $docsRaw !== '' ? '/' . $docsRaw : '';
        $browserPrefix = trim((string) config('claude-mirror.routes.browser_prefix', ''), '/');

        $paths = [
            'home' => $sub . ($browserPrefix !== '' ? '/' . $browserPrefix : '/'),
            'openai' => $sub . $clean((string) config('claude-mirror.routes.openai_prefix', 'v1'), 'v1'),
            'admin' => $sub . $clean((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), 'claude-mirror/admin'),
            'playground' => $sub . $clean((string) config('claude-mirror.routes.playground_prefix', 'claude-mirror/playground'), 'claude-mirror/playground'),
            'help' => $sub . $clean((string) config('claude-mirror.routes.help_prefix', 'claude-mirror/help'), 'claude-mirror/help'),
            'mirror_api' => $sub . $clean((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), 'claude-mirror/api'),
            'health' => $sub . $clean((string) config('claude-mirror.routes.health_path', 'claude-mirror/health'), 'claude-mirror/health'),
            'diagnostics' => $sub . $clean((string) config('claude-mirror.routes.diagnostics_path', 'claude-mirror/diagnostics'), 'claude-mirror/diagnostics'),
            'api_docs' => $sub . $docsBase . '/api-docs',
            'openapi' => $sub . $docsBase . '/openapi',
        ];

        $vars = [
            'originUrl' => $originUrl,
            'basePath' => $basePath,
            'baseUrl' => $baseUrl,
            'navPaths' => $paths,
            'stats' => $this->pool->getPoolStats(),
            'cacheDiag' => $this->cache->diagnostics(),
            'dynState' => $this->dynamicConfig->publicState(),
            'authEnabled' => $this->security->configuredApiKeys() !== [],
            'serverSoftware' => (string) ($request->server('SERVER_SOFTWARE') ?: ($_SERVER['SERVER_SOFTWARE'] ?? PHP_SAPI)),
            'httpsDetected' => $this->security->isSecureRequest($request),
            'curlHttp2Ready' => function_exists('curl_multi_init') && defined('CURL_HTTP_VERSION_2TLS'),
        ];

        extract($vars, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/../../resources/views/help.php';
        $html = (string) ob_get_clean();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
