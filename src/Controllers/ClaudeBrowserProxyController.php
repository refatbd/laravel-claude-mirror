<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Controllers\Concerns\ResolvesClaudeProxyContext;
use Refatbd\LaravelClaudeMirror\Services\ClaudeBrowserPatchManager;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\ClaudeUrlRewriter;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reverse-proxies Claude.ai web UI pages, static Next.js assets, and ClaudeUserContent
 * (Artifacts) in either subpath or subdomain mode while keeping `/` visually clean.
 */
class ClaudeBrowserProxyController extends Controller
{
    use ResolvesClaudeProxyContext;

    public function __construct(
        protected ClaudeTransportInterface $transport,
        protected ClaudeBrowserPatchManager $patcher,
        protected ClaudeUrlRewriter $rewriter,
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeClient $claudeClient,
        protected SecurityService $security,
        protected FailureTracker $failures,
        protected MirrorCache $cache
    ) {}

    public function noop(): Response
    {
        return response('', 204, ['Cache-Control' => 'no-store']);
    }

    public function assetsProxy(Request $request, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        $targetPath = '/' . ltrim($path, '/');
        return $this->forwardBrowserRequest($request, 'https://assets-proxy.anthropic.com', $targetPath, false, true);
    }

    public function usercontent(Request $request, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        $upstream = rtrim((string) config('claude-mirror.usercontent_upstream', 'https://www.claudeusercontent.com'), '/');
        $targetPath = '/' . ltrim($path, '/');

        return $this->forwardBrowserRequest($request, $upstream, $targetPath, true, true);
    }

    public function frame(Request $request, string $frameId, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        if (preg_match('/^[a-z0-9-]+$/', $frameId) !== 1) {
            return response()->json(['error' => 'Invalid artifact frame ID'], 400);
        }

        $upstream = 'https://' . $frameId . '.frame.claudeusercontent.com';
        $targetPath = '/' . ltrim($path, '/');

        return $this->forwardBrowserRequest($request, $upstream, $targetPath, true, true);
    }

    public function proxy(Request $request, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response('Misdirected Request: untrusted host header.', 421);
        }

        // Subdomain Artifact dispatch when configured
        if ((string) config('claude-mirror.artifacts.mode', 'subpath') === 'subdomain') {
            $host = strtolower($request->getHost());
            $ucDomain = strtolower(trim((string) config('claude-mirror.artifacts.usercontent_domain', '')));
            $frameDomain = strtolower(trim((string) config('claude-mirror.artifacts.frame_domain', '')));

            if ($ucDomain !== '' && $host === $ucDomain) {
                $targetPath = '/' . ltrim($request->path(), '/');
                $upstream = rtrim((string) config('claude-mirror.usercontent_upstream', 'https://www.claudeusercontent.com'), '/');
                return $this->forwardBrowserRequest($request, $upstream, $targetPath, true, true);
            }

            if ($frameDomain !== '' && str_ends_with($host, '.' . $frameDomain)) {
                $frameId = substr($host, 0, -(strlen($frameDomain) + 1));
                if (preg_match('/^[a-z0-9-]+$/', $frameId) !== 1) {
                    return response()->json(['error' => 'Invalid artifact frame subdomain'], 400);
                }
                $targetPath = '/' . ltrim($request->path(), '/');
                return $this->forwardBrowserRequest($request, 'https://' . $frameId . '.frame.claudeusercontent.com', $targetPath, true, true);
            }
        }

        $targetPath = '/' . ltrim($path, '/');
        if ($targetPath === '/' && $request->path() !== '/') {
            $targetPath = '/' . ltrim($request->path(), '/');
        }

        $upstream = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $isStatic = $this->isStaticAssetPath($targetPath);

        return $this->forwardBrowserRequest($request, $upstream, $targetPath, false, $isStatic);
    }

    protected function forwardBrowserRequest(
        Request $request,
        string $upstreamOrigin,
        string $targetPath,
        bool $isArtifactOrigin,
        bool $allowMissingToken
    ): Response {
        $ctx = $this->resolveClaudeProxyContext($request, null, $allowMissingToken);
        if ($ctx['short_circuit'] instanceof Response) {
            return $ctx['short_circuit'];
        }

        if (empty($ctx['token']) && empty($ctx['skip_token_pool']) && !$allowMissingToken) {
            return response(
                'Claude Mirror is not configured yet. Add a Claude sessionKey at /' . trim((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), '/') . '.',
                503,
                ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']
            );
        }

        $basePath = (string) ($ctx['base_path'] ?? '');
        if ($basePath !== '' && str_starts_with($targetPath, $basePath . '/')) {
            $targetPath = substr($targetPath, strlen($basePath)) ?: '/';
        } elseif ($basePath !== '' && $targetPath === $basePath) {
            $targetPath = '/';
        }

        $localOrigin = $this->security->resolveOrigin($request);
        $url = $this->resolveUpstreamTargetUrl($upstreamOrigin, $targetPath, $request, $ctx);
        $headers = $this->buildUpstreamHeaders($request, $ctx, $upstreamOrigin, $targetPath);
        $body = in_array($request->method(), ['GET', 'HEAD'], true) ? null : (string) $request->getContent();

        try {
            $upstream = $this->transport->send($request->method(), $url, [
                'headers' => $headers,
                'body' => $body,
                'proxy' => $this->resolveUpstreamProxy($ctx),
            ]);
        } catch (\Throwable $e) {
            $this->failures->record('upstream_transport_error', null, 'transport_error', $e->getMessage());
            $this->releaseClaudeProxyContext($ctx, false, 502, $e->getMessage());
            return response('Upstream Claude connection failed.', 502, ['Cache-Control' => 'no-store']);
        }

        $status = $upstream->statusCode();
        $contentType = $upstream->headerLine('Content-Type') ?: 'text/html; charset=utf-8';
        $rawBody = $upstream->body();

        if ($status === 401 || $status === 403 || ($status === 302 && str_contains(strtolower($upstream->headerLine('Location')), 'login'))) {
            $category = $status === 401 ? 'upstream_unauthorized' : 'upstream_cf_or_auth_blocked';
            $this->failures->record('upstream_http_' . $status, null, $category, $rawBody);
            $this->releaseClaudeProxyContext($ctx, false, $status, 'Upstream returned HTTP ' . $status);
        } else {
            $this->releaseClaudeProxyContext($ctx, $status < 500, $status);
        }

        $cleanedHeaders = $this->patcher->cleanHeaders($upstream->headers(), $isArtifactOrigin);
        $flatHeaders = [];
        foreach ($cleanedHeaders as $name => $values) {
            $flatHeaders[$name] = is_array($values) ? implode(', ', $values) : (string) $values;
        }
        if (isset($flatHeaders['Location'])) {
            $flatHeaders['Location'] = $this->rewriter->rewriteText($flatHeaders['Location'], $localOrigin, 'text/plain', $basePath);
        } elseif (isset($flatHeaders['location'])) {
            $flatHeaders['location'] = $this->rewriter->rewriteText($flatHeaders['location'], $localOrigin, 'text/plain', $basePath);
        }

        $flatHeaders['Alt-Svc'] = 'clear';

        $isHtml = stripos($contentType, 'text/html') !== false;
        $isRewritableText = $this->isRewritableText($contentType, $targetPath);

        if ($isHtml) {
            $outBody = $this->patcher->patchHtml($rawBody, $localOrigin, $basePath);
            $injector = ClaudeMirror::resolveBrowserHtmlInjector();
            if ($injector !== null) {
                $outBody = (string) $injector($outBody, $request, $ctx);
            }
            $flatHeaders['Cache-Control'] = 'no-store';
        } elseif ($isRewritableText) {
            $outBody = $this->rewriter->rewriteText($rawBody, $localOrigin, $contentType, $basePath);
            $flatHeaders['Cache-Control'] = 'no-store';
        } else {
            $outBody = $rawBody;
            $flatHeaders['Cache-Control'] ??= 'public, max-age=86400';
        }

        $headerFilter = ClaudeMirror::resolveBrowserResponseHeadersFilter();
        if ($headerFilter !== null) {
            $filtered = $headerFilter($flatHeaders, $request, $ctx);
            if (is_array($filtered)) {
                $flatHeaders = $filtered;
            }
        }

        $response = response($outBody, $status, $flatHeaders);
        return $this->attachAffinityCookieIfStandalone($response, $request, $ctx);
    }

    protected function guardRequest(Request $request): bool
    {
        $guard = ClaudeMirror::resolveProxyRequestGuard();
        return $guard === null || $guard($request) !== false;
    }

    protected function isStaticAssetPath(string $path): bool
    {
        return preg_match('#\.(js|mjs|css|woff2?|ttf|otf|png|jpg|jpeg|gif|svg|ico|json|webp|map)$#i', $path) === 1
            || str_starts_with($path, '/_next/')
            || str_starts_with($path, '/assets/')
            || str_starts_with($path, '/images/')
            || str_starts_with($path, '/fonts/');
    }

    protected function isRewritableText(string $contentType, string $path): bool
    {
        if (preg_match('#\.(?:m?js|css|json)$#i', $path) === 1) {
            return true;
        }

        $lower = strtolower(explode(';', $contentType, 2)[0]);
        return str_contains($lower, 'javascript')
            || str_contains($lower, 'ecmascript')
            || str_contains($lower, 'text/css')
            || str_contains($lower, 'application/json')
            || str_contains($lower, 'manifest+json');
    }
}
