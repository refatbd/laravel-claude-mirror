<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Controllers\Concerns\ForwardsClaudeRequestBody;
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
    use ForwardsClaudeRequestBody;
    use ResolvesClaudeProxyContext;

    public function __construct(
        protected ClaudeTransportInterface $transport,
        protected ClaudeBrowserPatchManager $patcher,
        protected ClaudeUrlRewriter $rewriter,
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeClient $claudeClient,
        protected SecurityService $security,
        protected FailureTracker $failures,
        protected ?MirrorCache $cache = null
    ) {
        $this->cache ??= new MirrorCache();
    }

    public function noop(): Response
    {
        return response('', 204, ['Cache-Control' => 'no-store']);
    }

    public function diag(Request $request): Response
    {
        if (!$this->guardRequest($request) || !$this->security->isAllowedHost($request->getHost())) {
            return response('', 204, ['Cache-Control' => 'no-store']);
        }
        $payload = json_decode((string) $request->getContent(), true);
        if (is_array($payload)) {
            $status = (int) ($payload['status'] ?? 0);
            $url = mb_strimwidth((string) ($payload['url'] ?? ''), 0, 180, '...');
            $ct = mb_strimwidth((string) ($payload['contentType'] ?? ''), 0, 80, '');
            $kind = preg_replace('/[^a-z0-9_]/i', '_', (string) ($payload['kind'] ?? 'client_waf_block'));
            if ($status >= 400 && $url !== '') {
                $this->failures->record(
                    'client_' . $kind . '_' . $status,
                    null,
                    'waf_or_client_http_' . $status,
                    "Client reported HTTP {$status} ({$ct}) on {$url}"
                );
            }
        }
        return response('', 204, ['Cache-Control' => 'no-store']);
    }

    public function assetsProxy(Request $request, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response('Misdirected Request: untrusted host header.', 421);
        }

        $targetPath = '/' . ltrim($path, '/');
        return $this->forwardBrowserRequest($request, 'https://assets-proxy.anthropic.com', $targetPath, false, true, false);
    }

    public function usercontent(Request $request, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response('Misdirected Request: untrusted host header.', 421);
        }

        $upstream = rtrim((string) config('claude-mirror.usercontent_upstream', 'https://www.claudeusercontent.com'), '/');
        $targetPath = '/' . ltrim($path, '/');
        $ucPrefix = '/' . trim((string) config('claude-mirror.artifacts.usercontent_prefix', '__claude_usercontent'), '/');
        $mount = (string) config('claude-mirror.artifacts.mode', 'subpath') !== 'subdomain' ? $ucPrefix : '';

        return $this->forwardBrowserRequest($request, $upstream, $targetPath, true, true, false, $mount);
    }

    public function aClaude(Request $request, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response('Misdirected Request: untrusted host header.', 421);
        }

        $targetPath = '/' . ltrim($path, '/');
        return $this->forwardBrowserRequest($request, 'https://a.claude.ai', $targetPath, true, true, false, '/__claude_a');
    }

    public function frame(Request $request, string $frameId, string $path = ''): Response
    {
        if (!$this->guardRequest($request)) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response('Misdirected Request: untrusted host header.', 421);
        }

        if (preg_match('/^[a-z0-9-]+$/', $frameId) !== 1) {
            return response()->json(['error' => 'Invalid artifact frame ID'], 400);
        }

        $upstream = 'https://' . $frameId . '.frame.claudeusercontent.com';
        $targetPath = '/' . ltrim($path, '/');
        $framePrefix = '/' . trim((string) config('claude-mirror.artifacts.frame_prefix', '__claude_frame'), '/');
        $mount = (string) config('claude-mirror.artifacts.mode', 'subpath') !== 'subdomain'
            ? $framePrefix . '/' . $frameId
            : '';

        return $this->forwardBrowserRequest($request, $upstream, $targetPath, true, true, false, $mount);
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
                $targetPath = $request->path() === '/' ? '/' : '/' . ltrim($request->path(), '/');
                $upstream = rtrim((string) config('claude-mirror.usercontent_upstream', 'https://www.claudeusercontent.com'), '/');
                return $this->forwardBrowserRequest($request, $upstream, $targetPath, true, true, false);
            }

            if ($frameDomain !== '' && str_ends_with($host, '.' . $frameDomain)) {
                $frameId = substr($host, 0, -(strlen($frameDomain) + 1));
                if (preg_match('/^[a-z0-9-]+$/', $frameId) !== 1) {
                    return response()->json(['error' => 'Invalid artifact frame subdomain'], 400);
                }
                $targetPath = $request->path() === '/' ? '/' : '/' . ltrim($request->path(), '/');
                return $this->forwardBrowserRequest($request, 'https://' . $frameId . '.frame.claudeusercontent.com', $targetPath, true, true, false);
            }
        }

        $targetPath = $this->resolveBrowserTargetPath($request);
        $upstream = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $isStatic = $this->isStaticAssetPath($targetPath);

        return $this->forwardBrowserRequest($request, $upstream, $targetPath, false, $isStatic, !$isStatic);
    }

    protected function forwardBrowserRequest(
        Request $request,
        string $upstreamOrigin,
        string $targetPath,
        bool $isArtifactOrigin,
        bool $allowMissingToken,
        bool $attachAffinity = true,
        string $artifactMountPrefix = ''
    ): Response {
        $isCacheableStatic = ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && $this->isCacheableStaticAsset($upstreamOrigin, $targetPath);
        $skipTokenPool = ($isCacheableStatic || $isArtifactOrigin) && ClaudeMirror::resolveWebContextResolver() === null;

        $request->attributes->set('claude_is_artifact_origin', $isArtifactOrigin);

        $ctx = $skipTokenPool
            ? $this->emptyProxyContext(false)
            : $this->resolveClaudeProxyContext($request, null, $allowMissingToken || $isCacheableStatic);
        $ctx['meta'] = array_merge($ctx['meta'] ?? [], [
            'is_artifact_origin' => $isArtifactOrigin,
        ]);

        if ($ctx['short_circuit'] instanceof Response) {
            return $ctx['short_circuit'];
        }

        if (!$skipTokenPool && empty($ctx['token']) && empty($ctx['skip_token_pool']) && !$allowMissingToken) {
            if (($ctx['meta']['pool_status'] ?? null) === 'busy') {
                $poolHeader = (string) config('claude-mirror.saas.pool_status_header', 'X-UniGPT-Pool-Status');
                $poolCode = (string) config('claude-mirror.saas.pool_busy_code', 'unigpt_pool_busy');
                return response()->json([
                    'error' => 'This workspace is busy. Please try again in a moment.',
                    'code' => $poolCode,
                ], 503, ['Retry-After' => '1', $poolHeader => 'busy', 'Cache-Control' => 'private, no-store']);
            }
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
        $rewriteOrigin = ($isArtifactOrigin && (string) config('claude-mirror.artifacts.mode', 'subpath') === 'subdomain')
            ? $this->security->resolveMainOrigin($request)
            : $localOrigin;

        $cacheKey = null;
        if ($isCacheableStatic && $this->shouldCacheStaticAssets()) {
            $cacheKey = $this->buildStaticAssetCacheKey($upstreamOrigin, $targetPath, $request, $rewriteOrigin, $basePath, $artifactMountPrefix);
            $cached = $this->cache->get($cacheKey);
            if (is_array($cached) && isset($cached['body_b64'], $cached['headers']) && is_string($cached['body_b64']) && is_array($cached['headers'])) {
                $decodedBody = base64_decode($cached['body_b64'], true);
                if ($decodedBody !== false) {
                    $cachedHeaders = $cached['headers'];
                    $headerFilter = ClaudeMirror::resolveBrowserResponseHeadersFilter();
                    if ($headerFilter !== null) {
                        $filtered = $headerFilter($cachedHeaders, $request, $ctx);
                        if (is_array($filtered)) {
                            $cachedHeaders = $filtered;
                        }
                    }
                    return response($decodedBody, (int) ($cached['status'] ?? 200), $cachedHeaders);
                }
            }
        }

        $url = $this->resolveUpstreamTargetUrl($upstreamOrigin, $targetPath, $request, $ctx);
        $headers = $this->buildUpstreamHeaders($request, $ctx, $upstreamOrigin, $targetPath, null, !$isArtifactOrigin);
        $body = $this->resolveRequestBodyAndHeaders($request, $headers);

        try {
            $upstream = $this->transport->send($request->method(), $url, [
                'headers' => $headers,
                'body' => $body,
                'proxy' => $this->resolveUpstreamProxy($ctx),
            ]);
            if ($upstream->statusCode() === 403
                && $request->isMethod('GET')
                && !$isCacheableStatic
                && ($ctx['token'] ?? null) instanceof \Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken
            ) {
                $this->claudeClient->captureEdgeCookiesFromHeaders($ctx['token'], $upstream->headers());
                $retryHeaders = $this->buildUpstreamHeaders($request, $ctx, $upstreamOrigin, $targetPath, null, !$isArtifactOrigin);
                $upstream = $this->transport->send($request->method(), $url, [
                    'headers' => $retryHeaders,
                    'body' => $body,
                    'proxy' => $this->resolveUpstreamProxy($ctx),
                ]);
            }
        } catch (\Throwable $e) {
            $this->failures->record('upstream_transport_error', null, 'transport_error', $e->getMessage());
            $this->releaseClaudeProxyContext($ctx, false, 502, $e->getMessage());
            return response('Upstream Claude connection failed.', 502, ['Cache-Control' => 'no-store']);
        }

        $status = $upstream->statusCode();
        if ($status !== 302 && ($ctx['token'] ?? null) instanceof \Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken) {
            $this->claudeClient->captureEdgeCookiesFromHeaders($ctx['token'], $upstream->headers());
        }
        $contentType = $upstream->headerLine('Content-Type') ?: 'text/html; charset=utf-8';
        $rawBody = $upstream->body();

        if (!$isArtifactOrigin
            && ($status === 401
                || $status === 403
                || $status === 429
                || (in_array($status, [301, 302, 303, 307, 308], true) && str_contains(strtolower($upstream->headerLine('Location')), 'login')))) {
            $category = $status === 401
                ? 'upstream_unauthorized'
                : ($status === 429 ? 'upstream_rate_limited' : 'upstream_cf_or_auth_blocked');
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
            $flatHeaders['Location'] = $this->rewriter->rewriteText($flatHeaders['Location'], $rewriteOrigin, 'text/plain', $basePath);
        } elseif (isset($flatHeaders['location'])) {
            $flatHeaders['location'] = $this->rewriter->rewriteText($flatHeaders['location'], $rewriteOrigin, 'text/plain', $basePath);
        }

        $flatHeaders['Alt-Svc'] = 'clear';

        $isHtml = stripos($contentType, 'text/html') !== false;
        $isRewritableText = $this->isRewritableText($contentType, $targetPath);
        $artifactMode = (string) config('claude-mirror.artifacts.mode', 'subpath');

        if ($isHtml) {
            $outBody = $this->patcher->patchHtml($rawBody, $rewriteOrigin, $basePath, $artifactMode, $artifactMountPrefix);
            $injector = ClaudeMirror::resolveBrowserHtmlInjector();
            if ($injector !== null) {
                $outBody = (string) $injector($outBody, $request, $ctx);
            }
            $flatHeaders['Cache-Control'] = 'no-store';
        } elseif ($isRewritableText) {
            $outBody = $this->rewriter->rewriteText($rawBody, $rewriteOrigin, $contentType, $basePath, $artifactMode, $artifactMountPrefix);
            if ($isCacheableStatic && $status === 200) {
                foreach (['Pragma', 'pragma', 'Expires', 'expires'] as $staleHeader) {
                    unset($flatHeaders[$staleHeader]);
                }
                $ttl = max(60, (int) config('claude-mirror.cache.static_ttl_seconds', 21600));
                $flatHeaders['Cache-Control'] = 'public, max-age=' . $ttl . ', immutable';
                $flatHeaders['Vary'] = 'Host';
            } else {
                $flatHeaders['Cache-Control'] = 'no-store';
            }
        } else {
            $outBody = $rawBody;
            if ($isCacheableStatic && $status === 200) {
                foreach (['Pragma', 'pragma', 'Expires', 'expires'] as $staleHeader) {
                    unset($flatHeaders[$staleHeader]);
                }
                $ttl = max(60, (int) config('claude-mirror.cache.static_ttl_seconds', 21600));
                $flatHeaders['Cache-Control'] = 'public, max-age=' . $ttl . ', immutable';
                $flatHeaders['Vary'] = 'Host';
            } else {
                $flatHeaders['Cache-Control'] ??= 'public, max-age=86400';
            }
        }

        if ($cacheKey !== null && $request->isMethod('GET') && $status === 200 && !$isHtml && $outBody !== '' && strlen($outBody) <= 2_000_000) {
            $ttl = max(60, (int) config('claude-mirror.cache.static_ttl_seconds', 21600));
            $this->cache->put($cacheKey, [
                'status' => $status,
                'headers' => $flatHeaders,
                'body_b64' => base64_encode($outBody),
            ], $ttl);
        }

        $headerFilter = ClaudeMirror::resolveBrowserResponseHeadersFilter();
        if ($headerFilter !== null) {
            $filtered = $headerFilter($flatHeaders, $request, $ctx);
            if (is_array($filtered)) {
                $flatHeaders = $filtered;
            }
        }

        $response = response($outBody, $status, $flatHeaders);
        $isRedirect = $status >= 300 && $status < 400;
        if (($isHtml || $isRedirect) && !$isArtifactOrigin) {
            $response = $this->attachClientSessionCookies($response, $request, $ctx);
            $response = $this->attachSafeUpstreamShellCookies($response, $request, $upstream->headers());
        }
        return $attachAffinity ? $this->attachAffinityCookieIfStandalone($response, $request, $ctx) : $response;
    }

    protected function resolveBrowserTargetPath(Request $request): string
    {
        $reqPath = $request->path();
        $normalized = ($reqPath === '/' || $reqPath === '') ? '/' : '/' . ltrim($reqPath, '/');

        $browserPrefix = trim((string) config('claude-mirror.routes.browser_prefix', ''), '/');
        if ($browserPrefix !== '') {
            $bp = '/' . $browserPrefix;
            if ($normalized === $bp) {
                $normalized = '/';
            } elseif (str_starts_with($normalized, $bp . '/')) {
                $normalized = substr($normalized, strlen($bp)) ?: '/';
            }
        }

        $nextPrefix = trim((string) config('claude-mirror.routes.next_prefix', '_next'), '/');
        if ($nextPrefix !== '' && $nextPrefix !== '_next') {
            $np = '/' . $nextPrefix;
            if ($normalized === $np || str_starts_with($normalized, $np . '/')) {
                $normalized = '/_next' . substr($normalized, strlen($np));
            }
        }

        $assetsPrefix = trim((string) config('claude-mirror.routes.assets_prefix', 'assets'), '/');
        if ($assetsPrefix !== '' && $assetsPrefix !== 'assets') {
            $ap = '/' . $assetsPrefix;
            if ($normalized === $ap || str_starts_with($normalized, $ap . '/')) {
                $normalized = '/assets' . substr($normalized, strlen($ap));
            }
        }

        return $normalized;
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
            || str_starts_with($path, '/libs/')
            || str_starts_with($path, '/images/')
            || str_starts_with($path, '/fonts/')
            || str_starts_with($path, '/cdn/');
    }

    protected function isCacheableStaticAsset(string $upstreamOrigin, string $targetPath): bool
    {
        if (str_starts_with($targetPath, '/_next/data/')) {
            return false;
        }

        if ($upstreamOrigin === 'https://assets-proxy.anthropic.com') {
            return true;
        }

        return str_starts_with($targetPath, '/_next/static/')
            || str_starts_with($targetPath, '/assets/')
            || str_starts_with($targetPath, '/libs/')
            || str_starts_with($targetPath, '/images/')
            || str_starts_with($targetPath, '/fonts/')
            || str_starts_with($targetPath, '/cdn/')
            || preg_match('#\.(?:woff2?|ttf|otf|png|jpe?g|gif|svg|ico|webp)$#i', $targetPath) === 1;
    }

    protected function shouldCacheStaticAssets(): bool
    {
        return (bool) config('claude-mirror.cache.static_assets', true)
            && (!$this->cache->isRedisActive() || (bool) config('claude-mirror.cache.assets_in_redis', true));
    }

    protected function buildStaticAssetCacheKey(
        string $upstreamOrigin,
        string $targetPath,
        Request $request,
        string $rewriteOrigin,
        string $basePath,
        string $artifactMountPrefix = ''
    ): string {
        $signature = implode('|', [
            $upstreamOrigin,
            $targetPath,
            (string) $request->getQueryString(),
            $rewriteOrigin,
            $basePath,
            $artifactMountPrefix,
            (string) config('claude-mirror.artifacts.mode', 'subpath'),
            (string) config('claude-mirror.routes.api_prefix', 'api'),
            (string) config('claude-mirror.routes.edge_api_prefix', 'edge-api'),
            (string) config('claude-mirror.routes.next_prefix', '_next'),
            (string) config('claude-mirror.routes.assets_prefix', 'assets'),
        ]);

        return 'static_asset:' . sha1($signature);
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
