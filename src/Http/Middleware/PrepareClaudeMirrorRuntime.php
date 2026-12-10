<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prepares universal reverse-proxy, Apache/Nginx/LiteSpeed/Caddy/Octane requests:
 *  - Applies live DB runtime overrides (Transport, Proxy, Artifacts, Redis, Server, CORS, Rate Limit)
 *  - Restores Authorization header from REDIRECT_HTTP_AUTHORIZATION (Apache mod_rewrite/FastCGI quirk)
 *  - Scopes trusted proxy X-Forwarded-* headers per request cleanly via try/finally
 *  - Applies dynamic CORS headers + OPTIONS preflight and optional fixed-window rate limiting
 *  - Disables zlib output compression outside PHPUnit tests
 */
class PrepareClaudeMirrorRuntime
{
    public function __construct(
        protected DynamicConfigService $dynamicConfig,
        protected ?SecurityService $security = null,
        protected ?MirrorCache $cache = null
    ) {
        $this->security ??= app()->bound(SecurityService::class) ? app(SecurityService::class) : new SecurityService();
        $this->cache ??= app()->bound(MirrorCache::class) ? app(MirrorCache::class) : new MirrorCache();
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->dynamicConfig->ensureApplied();
        $this->normalizeApacheAuthorizationHeader($request);

        if (!app()->runningUnitTests() && config('claude-mirror.server.disable_output_compression', true)) {
            @ini_set('zlib.output_compression', '0');
        }

        if (!config('claude-mirror.server.trust_proxies', true)) {
            return $this->processGatewayLifecycle($request, $next);
        }

        $prevProxies = SymfonyRequest::getTrustedProxies();
        $prevHeaders = SymfonyRequest::getTrustedHeaderSet();

        $trusted = $this->resolveTrustedProxyList($request);
        if ($trusted !== []) {
            $headerMask =
                SymfonyRequest::HEADER_X_FORWARDED_FOR |
                SymfonyRequest::HEADER_X_FORWARDED_HOST |
                SymfonyRequest::HEADER_X_FORWARDED_PORT |
                SymfonyRequest::HEADER_X_FORWARDED_PROTO;
            if (defined(SymfonyRequest::class . '::HEADER_X_FORWARDED_PREFIX')) {
                $headerMask |= SymfonyRequest::HEADER_X_FORWARDED_PREFIX;
            }
            SymfonyRequest::setTrustedProxies($trusted, $headerMask);
        }

        try {
            return $this->processGatewayLifecycle($request, $next);
        } finally {
            SymfonyRequest::setTrustedProxies($prevProxies, $prevHeaders);
        }
    }

    protected function processGatewayLifecycle(Request $request, Closure $next): Response
    {
        $isApiCorsTarget = $this->isApiCorsTarget($request);

        if ($isApiCorsTarget && $request->isMethod('OPTIONS')) {
            return $this->applyDynamicCorsHeaders(response('', 204), $request, true);
        }

        $rateLimitHeaders = [];
        if ($this->shouldRateLimit($request)) {
            $limitState = $this->consumeRateLimit($request);
            $rateLimitHeaders = $limitState['headers'];

            if ($limitState['exceeded']) {
                $requestId = trim((string) ($request->header('X-Request-Id') ?: ''));
                $isAnthropic = str_ends_with('/' . ltrim($request->path(), '/'), '/messages')
                    || $request->headers->has('anthropic-version');
                $msg = "Rate limit exceeded ({$limitState['max']} requests per {$limitState['decay']}s). Retry in {$limitState['retry_after']}s.";
                $payload = $isAnthropic
                    ? ($this->security ?? new SecurityService())->anthropicErrorEnvelope(429, $msg, 'rate_limit_error')
                    : ($this->security ?? new SecurityService())->apiErrorEnvelope(429, $msg, $requestId !== '' ? $requestId : null, 'rate_limit_exceeded');
                $response = response()->json($payload, 429);
                foreach ($rateLimitHeaders as $k => $v) {
                    $response->headers->set($k, $v);
                }
                return $isApiCorsTarget ? $this->applyDynamicCorsHeaders($response, $request) : $response;
            }
        }

        $response = $next($request);

        foreach ($rateLimitHeaders as $k => $v) {
            if (!$response->headers->has($k)) {
                $response->headers->set($k, $v);
            }
        }

        if ($isApiCorsTarget) {
            $response = $this->applyDynamicCorsHeaders($response, $request);
        }

        return $response;
    }

    protected function isApiCorsTarget(Request $request): bool
    {
        $path = ltrim($request->path(), '/');
        $openaiPrefix = trim((string) config('claude-mirror.routes.openai_prefix', 'v1'), '/');
        $mirrorApiPrefix = trim((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), '/');
        $docsPrefix = trim((string) config('claude-mirror.routes.docs_prefix', 'claude-mirror'), '/');
        $healthPath = trim((string) config('claude-mirror.routes.health_path', 'claude-mirror/health'), '/');
        $diagPath = trim((string) config('claude-mirror.routes.diagnostics_path', 'claude-mirror/diagnostics'), '/');

        return ($openaiPrefix !== '' && (
            $path === $openaiPrefix . '/models'
            || $path === $openaiPrefix . '/messages'
            || $path === $openaiPrefix . '/chat/completions'
            || $path === $openaiPrefix . '/capabilities'
        ))
            || ($mirrorApiPrefix !== '' && ($path === $mirrorApiPrefix || str_starts_with($path, $mirrorApiPrefix . '/')))
            || ($docsPrefix !== '' && $path === $docsPrefix . '/openapi')
            || $path === $healthPath
            || $path === $diagPath;
    }

    protected function applyDynamicCorsHeaders(Response $response, Request $request, bool $includePreflight = false): Response
    {
        if (!filter_var(config('claude-mirror.cors.enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            return $response;
        }

        $configured = trim((string) config('claude-mirror.cors.allowed_origins', '*'));
        $requestOrigin = trim((string) $request->header('Origin', ''));
        $matchedOrigin = null;

        if ($configured === '' || $configured === '*') {
            $matchedOrigin = '*';
        } else {
            $candidates = array_values(array_filter(array_map('trim', explode(',', $configured))));
            $normalizedRequestOrigin = rtrim(strtolower($requestOrigin), '/');
            foreach ($candidates as $candidate) {
                if ($candidate === '*') {
                    $matchedOrigin = '*';
                    break;
                }
                if ($normalizedRequestOrigin !== '' && rtrim(strtolower($candidate), '/') === $normalizedRequestOrigin) {
                    $matchedOrigin = $requestOrigin;
                    break;
                }
            }
        }

        if ($matchedOrigin === null) {
            return $response;
        }

        $response->headers->set('Access-Control-Allow-Origin', $matchedOrigin);
        if ($matchedOrigin !== '*') {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
            $existingVary = (string) $response->headers->get('Vary', '');
            if (!str_contains(strtolower($existingVary), 'origin')) {
                $response->headers->set('Vary', $existingVary !== '' ? $existingVary . ', Origin' : 'Origin');
            }
        }

        $expose = trim((string) config('claude-mirror.cors.expose_headers', ''));
        if ($expose !== '') {
            $response->headers->set('Access-Control-Expose-Headers', $expose);
        }

        if ($includePreflight) {
            $response->headers->set('Access-Control-Allow-Methods', (string) config('claude-mirror.cors.allow_methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS'));
            $response->headers->set('Access-Control-Allow-Headers', (string) config('claude-mirror.cors.allow_headers', 'Authorization, x-api-key, anthropic-version, Content-Type, X-Requested-With, X-Request-Id, Accept, Origin'));
            $response->headers->set('Access-Control-Max-Age', '86400');
        }

        return $response;
    }

    protected function shouldRateLimit(Request $request): bool
    {
        if (!filter_var(config('claude-mirror.rate_limit.enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $path = ltrim($request->path(), '/');
        $openaiPrefix = trim((string) config('claude-mirror.routes.openai_prefix', 'v1'), '/');
        $mirrorApiPrefix = trim((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), '/');

        return ($openaiPrefix !== '' && (
            $path === $openaiPrefix . '/models'
            || $path === $openaiPrefix . '/messages'
            || $path === $openaiPrefix . '/chat/completions'
        )) || ($mirrorApiPrefix !== '' && (
            $path === $mirrorApiPrefix . '/chat'
            || $path === $mirrorApiPrefix . '/files'
            || str_starts_with($path, $mirrorApiPrefix . '/conversations')
        ));
    }

    /**
     * @return array{exceeded: bool, max: int, decay: int, retry_after: int, headers: array<string, string>}
     */
    protected function consumeRateLimit(Request $request): array
    {
        $max = max(1, (int) config('claude-mirror.rate_limit.max_attempts', 180));
        $decay = max(1, (int) config('claude-mirror.rate_limit.decay_seconds', 60));

        $now = now()->getTimestamp();
        $windowId = intdiv($now, $decay);
        $resetAt = ($windowId + 1) * $decay;
        $retryAfter = max(1, $resetAt - $now);

        $identity = ($this->security ?? new SecurityService())->bearerToken($request)
            ?: ($request->ip() ?: 'unknown');
        $bucketKey = 'rl:' . $windowId . ':' . sha1($identity);

        $count = ($this->cache ?? new MirrorCache())->increment($bucketKey, 1, $decay + 5);
        $remaining = max(0, $max - $count);
        $exceeded = $count > $max;

        $headers = [
            'X-RateLimit-Limit' => (string) $max,
            'X-RateLimit-Remaining' => (string) $remaining,
            'X-RateLimit-Reset' => (string) $resetAt,
        ];
        if ($exceeded) {
            $headers['Retry-After'] = (string) $retryAfter;
        }

        return [
            'exceeded' => $exceeded,
            'max' => $max,
            'decay' => $decay,
            'retry_after' => $retryAfter,
            'headers' => $headers,
        ];
    }

    protected function normalizeApacheAuthorizationHeader(Request $request): void
    {
        if ($request->headers->has('Authorization')) {
            return;
        }

        foreach (['REDIRECT_HTTP_AUTHORIZATION', 'HTTP_AUTHORIZATION'] as $serverKey) {
            $raw = $request->server($serverKey) ?: ($_SERVER[$serverKey] ?? null);
            if (is_string($raw) && trim($raw) !== '') {
                $request->headers->set('Authorization', trim($raw));
                $request->server->set('HTTP_AUTHORIZATION', trim($raw));
                return;
            }
        }
    }

    /**
     * @return array<int, string>
     */
    protected function resolveTrustedProxyList(Request $request): array
    {
        $configured = trim((string) config('claude-mirror.server.trusted_proxies', '*'));
        if ($configured === '' || $configured === '*') {
            $remote = $request->server->get('REMOTE_ADDR');
            if (is_string($remote) && $remote !== '') {
                return [$remote];
            }
            return ['127.0.0.1', '::1'];
        }

        return array_values(array_filter(array_map('trim', explode(',', $configured))));
    }
}
