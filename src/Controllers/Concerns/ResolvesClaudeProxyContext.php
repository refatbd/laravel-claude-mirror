<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers\Concerns;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Http\Middleware\PreserveClaudeProxyRequest;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared proxy context resolver and upstream header/request builder for
 * ClaudeBrowserProxyController and ClaudeApiProxyController.
 */
trait ResolvesClaudeProxyContext
{
    /**
     * @return array{
     *     resolved_by_hook: bool,
     *     short_circuit: ?Response,
     *     token: ?ClaudeMirrorToken,
     *     upstream_url: ?string,
     *     upstream_headers: array<string, string>,
     *     http_proxy: ?string,
     *     skip_token_pool: bool,
     *     base_path: string,
     *     session_user: ?array<string, mixed>,
     *     session_account: ?array<string, mixed>,
     *     release: ?callable,
     *     managed_externally: bool,
     *     meta: array<string, mixed>
     * }
     */
    protected function resolveClaudeProxyContext(Request $request, ?string $orgId = null, bool $allowMissingToken = false): array
    {
        $resolver = ClaudeMirror::resolveWebContextResolver();
        if ($resolver !== null) {
            $custom = $resolver($request);
            if ($custom instanceof Response) {
                return $this->emptyProxyContext(true, $custom);
            }

            if (is_array($custom)) {
                if (($custom['response'] ?? null) instanceof Response) {
                    return $this->emptyProxyContext(true, $custom['response']);
                }

                $upstreamUrl = isset($custom['upstream_url']) && is_string($custom['upstream_url'])
                    ? rtrim(trim($custom['upstream_url']), '/')
                    : '';
                $upstreamUrl = $upstreamUrl !== '' ? $upstreamUrl : null;

                $rawBasePath = isset($custom['base_path']) && is_string($custom['base_path'])
                    ? '/' . trim($custom['base_path'], '/')
                    : '';
                if ($rawBasePath === '/') {
                    $rawBasePath = '';
                }

                $headers = [];
                if (isset($custom['upstream_headers']) && is_array($custom['upstream_headers'])) {
                    foreach ($custom['upstream_headers'] as $k => $v) {
                        if (is_string($k) && $k !== '' && (is_string($v) || is_numeric($v))) {
                            $headers[$k] = (string) $v;
                        }
                    }
                }

                $token = ($custom['token'] ?? null) instanceof ClaudeMirrorToken ? $custom['token'] : null;

                return [
                    'resolved_by_hook' => true,
                    'short_circuit' => null,
                    'token' => $token,
                    'upstream_url' => $upstreamUrl,
                    'upstream_headers' => $headers,
                    'http_proxy' => isset($custom['http_proxy']) && is_string($custom['http_proxy']) && trim($custom['http_proxy']) !== ''
                        ? trim($custom['http_proxy'])
                        : null,
                    'skip_token_pool' => (bool) ($custom['skip_token_pool'] ?? ($upstreamUrl !== null && $token === null)),
                    'base_path' => $rawBasePath,
                    'session_user' => isset($custom['session_user']) && is_array($custom['session_user']) ? $custom['session_user'] : null,
                    'session_account' => isset($custom['session_account']) && is_array($custom['session_account']) ? $custom['session_account'] : null,
                    'release' => is_callable($custom['release'] ?? null) ? $custom['release'] : null,
                    'managed_externally' => (bool) ($custom['managed_externally'] ?? false),
                    'meta' => isset($custom['meta']) && is_array($custom['meta']) ? $custom['meta'] : [],
                ];
            }
        }

        $preferredId = null;
        $affinityRaw = $request->cookies->get(SecurityService::AFFINITY_COOKIE);
        if (is_string($affinityRaw) && $affinityRaw !== '') {
            $verified = $this->security->verifyAffinity($affinityRaw);
            if ($verified !== null) {
                $preferredId = (string) $verified;
            }
        }

        $token = $this->pool->acquire($preferredId, $orgId);
        $release = null;
        if ($token !== null) {
            $released = false;
            $release = function (bool $success, ?int $statusCode, ?string $errorMessage) use ($token, &$released): void {
                if (!$released) {
                    $this->pool->release($token, $success, $statusCode, $errorMessage);
                    $released = true;
                }
            };
            $request->attributes->set(PreserveClaudeProxyRequest::RELEASE_SLOT, $release);
        }

        if (!$token && !$allowMissingToken) {
            return [
                'resolved_by_hook' => false,
                'short_circuit' => null,
                'token' => null,
                'upstream_url' => null,
                'upstream_headers' => [],
                'http_proxy' => null,
                'skip_token_pool' => false,
                'base_path' => '',
                'session_user' => null,
                'session_account' => null,
                'release' => null,
                'managed_externally' => false,
                'meta' => [],
            ];
        }

        return [
            'resolved_by_hook' => false,
            'short_circuit' => null,
            'token' => $token,
            'upstream_url' => null,
            'upstream_headers' => [],
            'http_proxy' => null,
            'skip_token_pool' => $token === null,
            'base_path' => '',
            'session_user' => null,
            'session_account' => null,
            'release' => $release,
            'managed_externally' => false,
            'meta' => [],
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    protected function releaseClaudeProxyContext(array $ctx, bool $success, ?int $statusCode = null, ?string $errorMessage = null): void
    {
        if (is_callable($ctx['release'] ?? null)) {
            ($ctx['release'])($success, $statusCode, $errorMessage);
            return;
        }

        if (($ctx['token'] ?? null) instanceof ClaudeMirrorToken && empty($ctx['managed_externally'])) {
            $this->pool->release($ctx['token'], $success, $statusCode, $errorMessage);
        }
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, string>
     */
    protected function buildUpstreamHeaders(
        Request $request,
        array $ctx,
        string $upstreamOrigin,
        string $targetPath,
        ?string $orgOverride = null,
        bool $includeSessionAuth = true
    ): array {
        $allowedForward = [
            'accept',
            'accept-language',
            'baggage',
            'cache-control',
            'content-type',
            'dnt',
            'pragma',
            'priority',
            'range',
            'sec-fetch-dest',
            'sec-fetch-mode',
            'sec-fetch-site',
            'sec-fetch-user',
            'sentry-trace',
            'x-activity-session-id',
            'x-app-locale',
            'x-client-request-id',
            'x-convert-pdf-token',
            'x-expected-account',
            'x-gated-held',
            'x-organization-uuid',
        ];

        $headers = [];
        foreach ($request->headers->all() as $rawName => $values) {
            $lower = strtolower((string) $rawName);
            if ($lower === 'cookie' || $lower === 'host' || $lower === 'origin' || $lower === 'referer' || $lower === 'content-length') {
                continue;
            }
            if (in_array($lower, $allowedForward, true)
                || str_starts_with($lower, 'anthropic-')
                || str_starts_with($lower, 'x-stainless-')
                || str_starts_with($lower, 'x-frame-')
                || str_starts_with($lower, 'connect-')) {
                $headers[$rawName] = is_array($values) ? implode(', ', $values) : (string) $values;
            }
        }

        $refererPath = $this->rewriteClientRefererPath($request, $ctx['base_path'] ?? '', $targetPath);
        if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
            $headers['Origin'] = rtrim($upstreamOrigin, '/');
        }
        $headers['Referer'] = rtrim($upstreamOrigin, '/') . $refererPath;

        /** @var ?ClaudeMirrorToken $token */
        $token = $ctx['token'] ?? null;
        if ($token instanceof ClaudeMirrorToken) {
            $headers['User-Agent'] = $token->user_agent ?: (string) config('claude-mirror.http.user_agent');
            $this->applyClaudeClientHints($request, $headers);
            if ($includeSessionAuth) {
                $extraCookies = $this->extractForwardableClientCookies($request, $targetPath, $headers['User-Agent']);
                $cookieHeader = $this->claudeClient->buildUpstreamCookieHeader($token, $orgOverride, $extraCookies);
                if ($cookieHeader !== '') {
                    $headers['Cookie'] = $cookieHeader;
                }
            }
        } else {
            $headers['User-Agent'] = (string) config('claude-mirror.http.user_agent');
        }

        if (!empty($ctx['upstream_headers']) && is_array($ctx['upstream_headers'])) {
            foreach ($ctx['upstream_headers'] as $k => $v) {
                $headers[(string) $k] = (string) $v;
            }
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    protected function resolveUpstreamTargetUrl(string $defaultOrigin, string $path, Request $request, array $ctx): string
    {
        $base = !empty($ctx['upstream_url']) && is_string($ctx['upstream_url'])
            ? rtrim($ctx['upstream_url'], '/')
            : rtrim($defaultOrigin, '/');

        $cleanPath = '/' . ltrim($path, '/');
        $rawQuery = $request->server->get('QUERY_STRING');
        $query = is_string($rawQuery) && $rawQuery !== '' ? $rawQuery : $request->getQueryString();

        return $base . $cleanPath . ($query !== null && $query !== '' ? '?' . $query : '');
    }

    /**
     * @param array<string, mixed> $ctx
     */
    protected function resolveUpstreamProxy(array $ctx): ?string
    {
        if (!empty($ctx['http_proxy']) && is_string($ctx['http_proxy'])) {
            return $ctx['http_proxy'];
        }

        /** @var ?ClaudeMirrorToken $token */
        $token = $ctx['token'] ?? null;
        if ($token instanceof ClaudeMirrorToken && $token->proxy_url) {
            return $token->proxy_url;
        }

        $global = config('claude-mirror.http.proxy');
        return is_string($global) && trim($global) !== '' ? trim($global) : null;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    protected function attachAffinityCookieIfStandalone(Response $response, Request $request, array $ctx): Response
    {
        if (!empty($ctx['resolved_by_hook'])) {
            return $response;
        }

        /** @var ?ClaudeMirrorToken $token */
        $token = $ctx['token'] ?? null;
        if (!$token instanceof ClaudeMirrorToken || !$token->exists) {
            return $response;
        }

        $signed = $this->security->signAffinity((int) $token->getKey());
        $response->headers->setCookie(new Cookie(
            SecurityService::AFFINITY_COOKIE,
            $signed,
            now()->addDays(7)->getTimestamp(),
            '/',
            null,
            $this->security->isSecureRequest($request),
            true,
            false,
            Cookie::SAMESITE_LAX
        ));

        return $response;
    }

    protected function applyClaudeClientHints(Request $request, array &$headers): void
    {
        $ua = (string) ($headers['User-Agent'] ?? '');
        $platform = match (true) {
            stripos($ua, 'Android') !== false => '"Android"',
            stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false => '"iOS"',
            stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false => '"macOS"',
            stripos($ua, 'Linux') !== false || stripos($ua, 'X11') !== false => '"Linux"',
            default => '"Windows"',
        };
        $mobile = (stripos($ua, 'Mobile') !== false || stripos($ua, 'Android') !== false || stripos($ua, 'iPhone') !== false)
            ? '?1'
            : '?0';

        if (preg_match('/Edg\/(\d+)/i', $ua, $edgeMatch)) {
            $major = $edgeMatch[1];
            $headers['sec-ch-ua'] = '"Microsoft Edge";v="' . $major . '", "Chromium";v="' . $major . '", "Not:A-Brand";v="24"';
            $headers['sec-ch-ua-mobile'] = $mobile;
            $headers['sec-ch-ua-platform'] = $platform;
        } elseif (preg_match('/Chrome\/(\d+)/i', $ua, $chromeMatch)) {
            $major = $chromeMatch[1];
            $headers['sec-ch-ua'] = '"Chromium";v="' . $major . '", "Not:A-Brand";v="24", "Google Chrome";v="' . $major . '"';
            $headers['sec-ch-ua-mobile'] = $mobile;
            $headers['sec-ch-ua-platform'] = $platform;
        }

        if ($request->headers->has('sec-fetch-site')) {
            $sfs = strtolower((string) $request->header('sec-fetch-site'));
            $headers['sec-fetch-site'] = $sfs === 'cross-site' ? 'none' : $sfs;
        }
    }

    /**
     * Emits non-HttpOnly non-secret marker cookies required by Claude.ai's browser shell
     * (`lastActiveOrg`, `sessionKeyLC`, `sessionKeyV3LC`, `anthropic-device-id`) without exposing sessionKey.
     */
    protected function attachClientSessionCookies(Response $response, Request $request, array $ctx): Response
    {
        /** @var ?ClaudeMirrorToken $token */
        $token = $ctx['token'] ?? null;
        if (!$token instanceof ClaudeMirrorToken) {
            return $response;
        }

        $isSecure = $this->security->isSecureRequest($request);
        $expiry = now()->addDays(7)->getTimestamp();
        $cookies = [];

        $orgId = trim((string) (($ctx['org_id'] ?? '') !== '' ? $ctx['org_id'] : ($token->org_id ?? '')));
        if ($orgId !== '') {
            $cookies['lastActiveOrg'] = [$orgId, $expiry];
        }

        if (is_string($token->session_key) && $token->session_key !== '') {
            $marker = $this->security->deriveClientSessionMarker($token);
            $cookies['sessionKeyLC'] = [$marker, $expiry];
            $cookies['sessionKeyV3LC'] = [$marker, $expiry];
        }

        $existingDeviceId = trim((string) $request->cookies->get('anthropic-device-id', ''));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $existingDeviceId) !== 1) {
            $cookies['anthropic-device-id'] = [
                $this->security->deriveClientDeviceId($token),
                now()->addDays(365)->getTimestamp(),
            ];
        }

        foreach ($cookies as $name => [$value, $exp]) {
            $response->headers->setCookie(new Cookie(
                $name,
                $value,
                $exp,
                '/',
                null,
                $isSecure,
                false,
                false,
                Cookie::SAMESITE_LAX
            ));
        }

        return $response;
    }

    /**
     * Propagates explicitly allowlisted non-secret Claude shell state cookies (`__Host-start-file`,
     * `ion-vk`, `activitySessionId`, etc.) from upstream HTML responses onto the mirror origin.
     *
     * @param array<string, mixed> $upstreamHeaders
     */
    protected function attachSafeUpstreamShellCookies(Response $response, Request $request, array $upstreamHeaders): Response
    {
        $allowlist = [
            '__host-start-file',
            '__host-start-wait',
            '__host-chat-host',
            '__host-kept-build',
            '__host-kept-pages',
            'ion-vk',
            'activitysessionid',
        ];

        $isSecure = $this->security->isSecureRequest($request);
        $isTrustworthyOrigin = $isSecure || $this->isLoopbackHost($request->getHost());
        $expiry = now()->addDays(27)->getTimestamp();

        foreach ($upstreamHeaders as $headerName => $values) {
            if (strtolower((string) $headerName) !== 'set-cookie') {
                continue;
            }
            foreach ((array) $values as $line) {
                $pair = trim(explode(';', (string) $line, 2)[0]);
                if ($pair === '' || !str_contains($pair, '=')) {
                    continue;
                }
                [$name, $value] = explode('=', $pair, 2);
                $name = trim($name);
                $lower = strtolower($name);
                $value = trim($value);
                if ($value === '' || !in_array($lower, $allowlist, true)) {
                    continue;
                }
                $isHostPrefixed = str_starts_with($lower, '__host-');
                if ($isHostPrefixed && !$isTrustworthyOrigin) {
                    continue;
                }
                $response->headers->setCookie(new Cookie(
                    $name,
                    $value,
                    $expiry,
                    '/',
                    null,
                    $isHostPrefixed ? true : $isSecure,
                    false,
                    false,
                    Cookie::SAMESITE_LAX
                ));
            }
        }

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function extractForwardableClientCookies(Request $request, string $targetPath, string $userAgent): array
    {
        $extraBlocked = array_map(
            static fn ($c): string => strtolower(trim((string) $c)),
            (array) config('claude-mirror.saas.blocked_client_cookies', ['unigpt_proxy_session', 'unigpt_device_uuid'])
        );
        $blocked = array_values(array_unique(array_merge([
            'sessionkey',
            'lastactiveorg',
            'cf_clearance',
            'routinghint',
            '__cf_bm',
            '_cfuvid',
            strtolower(SecurityService::AFFINITY_COOKIE),
            strtolower(SecurityService::ADMIN_COOKIE),
            'laravel_session',
            'xsrf-token',
            'mirror_control',
            'unigpt_proxy_session',
            'unigpt_device_uuid',
            strtolower((string) config('session.cookie', 'laravel_session')),
        ], $extraBlocked)));

        $collected = [];
        $rawCookieHeader = (string) $request->headers->get('Cookie', '');
        if ($rawCookieHeader !== '') {
            foreach (explode(';', $rawCookieHeader) as $segment) {
                $segment = trim($segment);
                if ($segment === '' || !str_contains($segment, '=')) {
                    continue;
                }
                [$name, $value] = explode('=', $segment, 2);
                $collected[trim($name)] = trim($value);
            }
        }

        foreach ($request->cookies->all() as $name => $value) {
            if (is_string($name) && (is_string($value) || is_numeric($value)) && !array_key_exists($name, $collected)) {
                $collected[$name] = (string) $value;
            }
        }

        $forward = [];
        $hasStartFile = false;
        foreach ($collected as $name => $value) {
            $lower = strtolower($name);
            if ($name === '' || $value === '' || in_array($lower, $blocked, true) || str_starts_with($lower, 'remember_')) {
                continue;
            }
            if ($lower === '__host-start-file') {
                $hasStartFile = true;
            }
            $forward[$name] = $value;
        }

        // Plain non-loopback HTTP origins drop __Host- cookies per RFC 6265bis; keep edge-api shell bootstrap aligned.
        if (!$hasStartFile && str_starts_with($targetPath, '/edge-api/') && !str_contains($userAgent, 'Electron/')) {
            $forward['__Host-start-file'] = 'shell.en-US';
        }

        return $forward;
    }

    private function isLoopbackHost(string $host): bool
    {
        $normalized = strtolower(trim($host, "[] \t\n\r\0\x0B"));
        return in_array($normalized, ['127.0.0.1', 'localhost', '::1'], true);
    }

    protected function rewriteClientRefererPath(Request $request, string $basePath, string $fallbackPath): string
    {
        $rawInternal = trim((string) config('claude-mirror.saas.internal_prefix', '/_unigpt'), '/');
        $internalPrefix = '/' . ($rawInternal !== '' ? $rawInternal : '_unigpt') . '/';
        $referer = (string) $request->headers->get('Referer', '');
        if ($referer !== '') {
            $parsed = parse_url($referer, PHP_URL_PATH);
            if (is_string($parsed) && $parsed !== '') {
                if (str_starts_with($parsed, $internalPrefix)) {
                    return '/' . ltrim($fallbackPath, '/');
                }
                if ($basePath !== '' && str_starts_with($parsed, $basePath)) {
                    $parsed = substr($parsed, strlen($basePath)) ?: '/';
                }
                return '/' . ltrim($parsed, '/');
            }
        }

        return '/' . ltrim($fallbackPath, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyProxyContext(bool $resolvedByHook, ?Response $response = null): array
    {
        return [
            'resolved_by_hook' => $resolvedByHook,
            'short_circuit' => $response,
            'token' => null,
            'upstream_url' => null,
            'upstream_headers' => [],
            'http_proxy' => null,
            'skip_token_pool' => true,
            'base_path' => '',
            'session_user' => null,
            'session_account' => null,
            'release' => null,
            'managed_externally' => true,
            'meta' => [],
        ];
    }
}
