<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers\Concerns;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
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
            'release' => null,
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
    protected function buildUpstreamHeaders(Request $request, array $ctx, string $upstreamOrigin, string $targetPath, ?string $orgOverride = null): array
    {
        $allowedForward = [
            'accept',
            'accept-language',
            'cache-control',
            'content-type',
            'pragma',
            'priority',
            'range',
        ];

        $headers = [];
        foreach ($request->headers->all() as $rawName => $values) {
            $lower = strtolower((string) $rawName);
            if ($lower === 'cookie' || $lower === 'host' || $lower === 'origin' || $lower === 'referer' || $lower === 'content-length') {
                continue;
            }
            if (in_array($lower, $allowedForward, true)
                || str_starts_with($lower, 'anthropic-')
                || str_starts_with($lower, 'x-stainless-')) {
                $headers[$rawName] = is_array($values) ? implode(', ', $values) : (string) $values;
            }
        }

        $refererPath = $this->rewriteClientRefererPath($request, $ctx['base_path'] ?? '', $targetPath);
        $headers['Origin'] = rtrim($upstreamOrigin, '/');
        $headers['Referer'] = rtrim($upstreamOrigin, '/') . $refererPath;

        /** @var ?ClaudeMirrorToken $token */
        $token = $ctx['token'] ?? null;
        if ($token instanceof ClaudeMirrorToken) {
            $headers['User-Agent'] = $token->user_agent ?: (string) config('claude-mirror.http.user_agent');
            $cookieHeader = $this->claudeClient->buildUpstreamCookieHeader($token, $orgOverride);
            if ($cookieHeader !== '') {
                $headers['Cookie'] = $cookieHeader;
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
        $query = $request->getQueryString();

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

    protected function rewriteClientRefererPath(Request $request, string $basePath, string $fallbackPath): string
    {
        $referer = (string) $request->headers->get('Referer', '');
        if ($referer !== '') {
            $parsed = parse_url($referer, PHP_URL_PATH);
            if (is_string($parsed) && $parsed !== '') {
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
