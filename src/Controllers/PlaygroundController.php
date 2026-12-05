<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\Services\ClaudeModelCatalog;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the self-contained Interactive API Playground (/claude-mirror/playground) supporting
 * both Anthropic (/v1/messages) and OpenAI (/v1/chat/completions) testing, file uploads, and history.
 */
class PlaygroundController extends Controller
{
    public function __construct(
        protected SecurityService $security,
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeModelCatalog $catalog
    ) {}

    public function index(Request $request): Response
    {
        $basePath = $this->security->resolveBasePath($request);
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

        $token = $this->pool->acquire();
        try {
            $models = $this->catalog->listModels($token);
        } finally {
            if ($token) {
                $this->pool->release($token, true);
            }
        }

        $vars = [
            'originUrl' => $this->security->resolveOrigin($request),
            'baseUrl' => $this->security->resolveBaseUrl($request),
            'navPaths' => $paths,
            'models' => $models,
            'poolStats' => $this->pool->getPoolStats(),
        ];

        extract($vars, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/../../resources/views/playground.php';
        $html = (string) ob_get_clean();

        $res = response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);

        if ($this->security->authorizeAdmin($request)) {
            return $this->security->attachControlCookie($res, $request);
        }

        return $res;
    }
}
