<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorSetting;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Handles admin authorization (SaaS hook -> admin_key -> local-only fallback),
 * programmatic /v1 API key & signed browser control cookies, token-affinity cookies,
 * host allowlist enforcement, and origin/scheme resolution.
 */
class SecurityService
{
    public const ADMIN_COOKIE = 'claude_mirror_admin';
    public const AFFINITY_COOKIE = 'claude_mirror_affinity';
    public const CONTROL_COOKIE_NAME = 'claude_mirror_control';
    private const SECRET_SETTING_KEY = 'security.hmac_secret';

    public function authorizeAdmin(Request $request): bool
    {
        $authorizer = ClaudeMirror::resolveAdminAuthorizer();
        if ($authorizer !== null) {
            return (bool) $authorizer($request);
        }

        $configuredKey = trim((string) config('claude-mirror.admin.key', ''));
        if ($configuredKey !== '') {
            if ($this->matchesAdminKey($this->bearerToken($request))
                || $this->matchesAdminKey((string) $request->headers->get('X-Admin-Key', ''))
                || $this->hasValidAdminCookie($request)) {
                return true;
            }
            return false;
        }

        if (app()->environment(['local', 'testing'])) {
            return true;
        }

        return (bool) config('claude-mirror.admin.allow_unauthenticated', false);
    }

    public function hasAdminKeyConfigured(): bool
    {
        return trim((string) config('claude-mirror.admin.key', '')) !== '';
    }

    public function matchesAdminKey(?string $candidate): bool
    {
        $configured = trim((string) config('claude-mirror.admin.key', ''));
        if ($configured === '' || $candidate === null || trim($candidate) === '') {
            return false;
        }

        return hash_equals($configured, trim($candidate));
    }

    public function hasValidAdminCookie(Request $request): bool
    {
        $raw = (string) $request->cookies->get(self::ADMIN_COOKIE, '');
        if ($raw === '' || !str_contains($raw, '.')) {
            return false;
        }

        [$payload, $sig] = explode('.', $raw, 2);
        $expected = hash_hmac('sha256', $payload, $this->hmacSecret());
        if (!hash_equals($expected, $sig)) {
            return false;
        }

        $decoded = json_decode(base64_decode(strtr($payload, '-_', '+/'), true) ?: '', true);
        if (!is_array($decoded) || ($decoded['exp'] ?? 0) < time()) {
            return false;
        }

        return hash_equals(hash('sha256', trim((string) config('claude-mirror.admin.key', ''))), (string) ($decoded['kh'] ?? ''));
    }

    public function issueAdminCookieResponse(Response $response, Request $request): Response
    {
        $keyHash = hash('sha256', trim((string) config('claude-mirror.admin.key', '')));
        $payload = rtrim(strtr(base64_encode((string) json_encode([
            'kh' => $keyHash,
            'exp' => time() + 86400 * 14,
        ])), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, $this->hmacSecret());

        $response->headers->setCookie(new Cookie(
            self::ADMIN_COOKIE,
            $payload . '.' . $sig,
            now()->addDays(14)->getTimestamp(),
            '/',
            null,
            $this->isSecureRequest($request),
            true,
            false,
            Cookie::SAMESITE_LAX
        ));

        return $this->attachControlCookie($response, $request);
    }

    public function clearAdminCookieResponse(Response $response): Response
    {
        $response->headers->clearCookie(self::ADMIN_COOKIE, '/');
        return $response;
    }

    /**
     * @return array<int, string>
     */
    public function configuredApiKeys(): array
    {
        $raw = (string) config('claude-mirror.api_key', '');
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public function matchesApiKey(?string $candidate): bool
    {
        if ($candidate === null || trim($candidate) === '') {
            return false;
        }

        $trimmed = trim($candidate);
        foreach ($this->configuredApiKeys() as $key) {
            if (hash_equals($key, $trimmed)) {
                return true;
            }
        }

        return false;
    }

    public function maskedApiKey(): string
    {
        $keys = $this->configuredApiKeys();
        if ($keys === []) {
            return 'Not Configured (Open Local Mode)';
        }

        $first = $keys[0];
        if (strlen($first) <= 8) {
            return str_repeat('*', strlen($first));
        }

        return substr($first, 0, 8) . str_repeat('*', max(8, strlen($first) - 8));
    }

    public function issueControlCookieValue(): string
    {
        $secret = $this->hmacSecret();
        $nonce = substr(hash_hmac('sha256', 'claude-mirror-control-v1', $secret), 0, 24);
        $sig = hash_hmac('sha256', $nonce, $secret);
        return $nonce . '.' . $sig;
    }

    public function hasValidControlCookie(Request $request): bool
    {
        $raw = (string) $request->cookies->get(self::CONTROL_COOKIE_NAME, '');
        if ($raw === '' || !str_contains($raw, '.')) {
            return false;
        }

        return hash_equals($this->issueControlCookieValue(), $raw);
    }

    public function attachControlCookie(Response $response, Request $request): Response
    {
        $response->headers->setCookie(new Cookie(
            self::CONTROL_COOKIE_NAME,
            $this->issueControlCookieValue(),
            now()->addDays(30)->getTimestamp(),
            '/',
            null,
            $this->isSecureRequest($request),
            true,
            false,
            Cookie::SAMESITE_LAX
        ));

        return $response;
    }

    public function authorizePublicApi(Request $request): bool
    {
        $customAuthenticator = ClaudeMirror::resolveApiKeyAuthenticator();
        if ($customAuthenticator !== null) {
            $token = $this->bearerToken($request);
            if ($token !== null) {
                $authResult = $customAuthenticator($token, $request);
                if ($authResult !== false && $authResult !== null) {
                    $request->attributes->set('claude_mirror.auth_context', $authResult);
                    return true;
                }

                if ($this->matchesApiKey($token)) {
                    $request->attributes->set('claude_mirror.auth_context', ['type' => 'static_api_key']);
                    return true;
                }

                return false;
            }

            if ($this->hasValidControlCookie($request)) {
                $request->attributes->set('claude_mirror.auth_context', ['type' => 'control_cookie']);
                return true;
            }

            return false;
        }

        if ($this->configuredApiKeys() === []) {
            if (app()->environment(['local', 'testing'])
                || (bool) config('claude-mirror.api_allow_unauthenticated', false)) {
                return true;
            }

            if ($this->hasValidControlCookie($request)) {
                $request->attributes->set('claude_mirror.auth_context', ['type' => 'control_cookie']);
                return true;
            }

            return false;
        }

        if ($this->matchesApiKey($this->bearerToken($request))) {
            $request->attributes->set('claude_mirror.auth_context', ['type' => 'static_api_key']);
            return true;
        }

        if ($this->hasValidControlCookie($request)) {
            $request->attributes->set('claude_mirror.auth_context', ['type' => 'control_cookie']);
            return true;
        }

        return false;
    }

    public function authorizeControlEndpoint(Request $request): bool
    {
        $customAuthenticator = ClaudeMirror::resolveApiKeyAuthenticator();
        if ($customAuthenticator !== null) {
            $token = $this->bearerToken($request);
            if ($token !== null) {
                $authResult = $customAuthenticator($token, $request);
                if ($authResult !== false && $authResult !== null) {
                    return true;
                }
                return $this->matchesApiKey($token);
            }

            return $this->hasAuthorizedAdminOrControlSession($request);
        }

        if ($this->configuredApiKeys() === []) {
            if (app()->environment(['local', 'testing'])
                || (bool) config('claude-mirror.api_allow_unauthenticated', false)) {
                return true;
            }

            return $this->hasAuthorizedAdminOrControlSession($request);
        }

        if ($this->matchesApiKey($this->bearerToken($request))) {
            return true;
        }

        return $this->hasAuthorizedAdminOrControlSession($request);
    }

    protected function hasAuthorizedAdminOrControlSession(Request $request): bool
    {
        if ($this->hasValidControlCookie($request)) {
            return true;
        }

        if ($this->hasAdminKeyConfigured() && $this->hasValidAdminCookie($request)) {
            return true;
        }

        return ClaudeMirror::resolveAdminAuthorizer() !== null && $this->authorizeAdmin($request);
    }

    public function signAffinity(int $tokenId): string
    {
        $payload = (string) $tokenId;
        $sig = hash_hmac('sha256', 'affinity|' . $payload, $this->hmacSecret());
        return $payload . '.' . $sig;
    }

    public function verifyAffinity(?string $cookie): ?int
    {
        if ($cookie === null || $cookie === '' || !str_contains($cookie, '.')) {
            return null;
        }

        [$payload, $sig] = explode('.', $cookie, 2);
        if ($payload === '' || !ctype_digit($payload)) {
            return null;
        }

        $expected = hash_hmac('sha256', 'affinity|' . $payload, $this->hmacSecret());
        return hash_equals($expected, $sig) ? (int) $payload : null;
    }

    /**
     * Host headers that always identify this machine.
     */
    private const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    /**
     * Reduce a Host header to a bare hostname, port and brackets removed.
     *
     * Splitting on the first colon loses every IPv6 literal, because "[::1]:8000"
     * and "::1" both carry colons inside the address. parse_url() is no help on
     * its own either: it reads "http://::1" as the host ":", so the literals are
     * separated out before it is asked anything.
     */
    private function normaliseHost(?string $host): string
    {
        $host = trim((string) $host);
        if ($host === '') {
            return '';
        }

        // "[::1]" or "[::1]:8000" — the form a browser actually sends.
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');

            return $end === false ? '' : strtolower(substr($host, 1, $end - 1));
        }

        // "::1" — not a valid Host header, but the form configuration lists and
        // PHP's own constants use, so it is accepted when comparing.
        if (substr_count($host, ':') > 1) {
            return strtolower($host);
        }

        $parsed = parse_url('http://' . $host, PHP_URL_HOST);

        return is_string($parsed) ? strtolower(trim($parsed, '[]')) : '';
    }

    public function isAllowedHost(?string $host): bool
    {
        $allowed = config('claude-mirror.allowed_hosts', []);
        if (!is_array($allowed)) {
            $allowed = [];
        }

        $hostname = $this->normaliseHost($host);
        if ($hostname === '') {
            return false;
        }

        // An empty allowlist means the deployment has not restricted anything.
        if ($allowed === []) {
            return true;
        }

        // A request addressed to this machine is never a misdirected one, and the
        // application's own host is implied by APP_URL. Both are accepted before
        // the list is consulted, matching laravel-chatgpt-mirror; without them a
        // non-empty list locks out local development and any reverse proxy that
        // forwards Host: 127.0.0.1 rather than the public name.
        if (in_array($hostname, self::LOOPBACK_HOSTS, true)) {
            return true;
        }

        $appHost = $this->normaliseHost((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));
        if ($appHost !== '' && $hostname === $appHost) {
            return true;
        }

        foreach ($allowed as $entry) {
            $pattern = strtolower(trim((string) $entry));
            if ($pattern === '') {
                continue;
            }
            if ($hostname === $pattern) {
                return true;
            }
            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1);
                if (strlen($hostname) > strlen($suffix) && str_ends_with($hostname, $suffix)) {
                    return true;
                }
            }
        }

        if ((string) config('claude-mirror.artifacts.mode', 'subpath') === 'subdomain') {
            $ucDomain = $this->normaliseHost((string) config('claude-mirror.artifacts.usercontent_domain', ''));
            if ($ucDomain !== '' && $hostname === $ucDomain) {
                return true;
            }

            $frameDomain = $this->normaliseHost((string) config('claude-mirror.artifacts.frame_domain', ''));
            if ($frameDomain !== '' && str_ends_with($hostname, '.' . $frameDomain)) {
                $frameId = substr($hostname, 0, -(strlen($frameDomain) + 1));
                if ($frameId !== '' && preg_match('/^[a-z0-9-]+$/', $frameId) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    public function resolveMainOrigin(Request $request): string
    {
        $scheme = $this->resolveScheme($request);

        $configuredDomain = trim((string) config('claude-mirror.routes.domain', ''));
        $configuredDomain = preg_replace('#^https?://#i', '', $configuredDomain) ?? $configuredDomain;
        $configuredDomain = rtrim($configuredDomain, '/');

        $incomingHttpHost = trim((string) ($request->headers->get('X-Forwarded-Host') ?: $request->getHttpHost() ?: ''));
        $incomingPort = str_contains($incomingHttpHost, ':') ? explode(':', $incomingHttpHost, 2)[1] : null;

        if ($configuredDomain !== '') {
            if ($incomingPort !== null && $incomingPort !== '' && !str_contains($configuredDomain, ':')) {
                return $scheme . '://' . $configuredDomain . ':' . $incomingPort;
            }
            return $scheme . '://' . $configuredDomain;
        }

        $ucDomain = strtolower(explode(':', trim((string) config('claude-mirror.artifacts.usercontent_domain', '')), 2)[0]);
        $frameDomain = strtolower(explode(':', trim((string) config('claude-mirror.artifacts.frame_domain', '')), 2)[0]);
        $allowed = config('claude-mirror.allowed_hosts', []);
        if (is_array($allowed)) {
            foreach ($allowed as $entry) {
                $candidate = trim((string) $entry);
                $candidateLower = strtolower(explode(':', $candidate, 2)[0]);
                if ($candidate === '' || str_starts_with($candidate, '*')) {
                    continue;
                }
                if ($candidateLower === $ucDomain || $candidateLower === $frameDomain) {
                    continue;
                }
                if ($incomingPort !== null && $incomingPort !== '' && !str_contains($candidate, ':')) {
                    return $scheme . '://' . $candidate . ':' . $incomingPort;
                }
                return $scheme . '://' . $candidate;
            }
        }

        return $this->resolveOrigin($request);
    }

    public function resolveOrigin(Request $request): string
    {
        $scheme = $this->resolveScheme($request);
        $host = trim((string) ($request->headers->get('X-Forwarded-Host') ?: $request->getHttpHost() ?: '127.0.0.1'));

        return $scheme . '://' . $host;
    }

    public function resolveBasePath(Request $request): string
    {
        $ctx = $request->attributes->get('claude_mirror_web_context');
        if (is_array($ctx) && !empty($ctx['base_path']) && is_string($ctx['base_path'])) {
            return '/' . trim($ctx['base_path'], '/');
        }

        $forwardedPrefix = trim((string) $request->headers->get('X-Forwarded-Prefix', ''));
        if ($forwardedPrefix !== '') {
            $clean = trim($forwardedPrefix, '/');
            return $clean !== '' ? '/' . $clean : '';
        }

        $baseUrl = rtrim((string) $request->getBaseUrl(), '/');
        if ($baseUrl !== '' && !str_ends_with($baseUrl, '.php')) {
            return $baseUrl;
        }

        $appUrlPath = trim((string) parse_url((string) config('app.url', ''), PHP_URL_PATH), '/');
        if ($appUrlPath !== '') {
            return '/' . $appUrlPath;
        }

        return '';
    }

    public function resolveBaseUrl(Request $request): string
    {
        return $this->resolveOrigin($request) . $this->resolveBasePath($request);
    }

    public function isSecureRequest(Request $request): bool
    {
        $forceHttps = config('claude-mirror.server.force_https');
        if (is_bool($forceHttps)) {
            return $forceHttps;
        }

        return $request->isSecure()
            || strtolower((string) $request->headers->get('X-Forwarded-Proto', '')) === 'https';
    }

    protected function resolveScheme(Request $request): string
    {
        $forceHttps = config('claude-mirror.server.force_https');
        if (is_bool($forceHttps)) {
            return $forceHttps ? 'https' : 'http';
        }

        $proto = strtolower((string) ($request->headers->get('X-Forwarded-Proto') ?: $request->getScheme() ?: 'http'));
        return str_starts_with($proto, 'https') ? 'https' : 'http';
    }

    public function bearerToken(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            return trim($m[1]);
        }

        $xApiKey = trim((string) $request->headers->get('x-api-key', ''));
        if ($xApiKey !== '') {
            return $xApiKey;
        }

        $queryKey = trim((string) $request->query('api_key', ''));
        if ($queryKey !== '') {
            return $queryKey;
        }

        return null;
    }

    /**
     * Normalized OpenAI-compatible JSON error envelope.
     *
     * @return array<string, mixed>
     */
    public function apiErrorEnvelope(int $status, string $message, ?string $requestId = null, ?string $code = null): array
    {
        $type = match (true) {
            $status === 401 => 'authentication_error',
            $status === 429 => 'rate_limit_error',
            $status >= 500 => 'api_error',
            default => 'invalid_request_error',
        };

        return [
            'error' => [
                'message' => ClaudeUrlRewriter::scrubSecretTokens($message),
                'type' => $type,
                'param' => null,
                'code' => $code ?? ($status === 429 ? 'rate_limit_exceeded' : 'mirror_error'),
                'request_id' => $requestId,
            ],
        ];
    }

    /**
     * Normalized Anthropic Messages API JSON error envelope.
     *
     * @return array<string, mixed>
     */
    public function anthropicErrorEnvelope(int $status, string $message, ?string $typeOverride = null): array
    {
        $type = $typeOverride ?? match ($status) {
            400, 422 => 'invalid_request_error',
            401 => 'authentication_error',
            403 => 'permission_error',
            404 => 'not_found_error',
            429 => 'rate_limit_error',
            529 => 'overloaded_error',
            default => 'api_error',
        };

        return [
            'type' => 'error',
            'error' => [
                'type' => $type,
                'message' => ClaudeUrlRewriter::scrubSecretTokens($message),
            ],
        ];
    }

    public function deriveClientSessionMarker(ClaudeMirrorToken $token): string
    {
        return 'cm_' . substr(hash_hmac('sha256', 'client-lc|' . $this->clientTokenSeed($token), $this->hmacSecret()), 0, 24);
    }

    public function deriveClientDeviceId(ClaudeMirrorToken $token): string
    {
        $hex = substr(hash_hmac('sha256', 'device-id|' . $this->clientTokenSeed($token), $this->hmacSecret()), 0, 32);
        $bytes = hex2bin($hex);
        if ($bytes === false || strlen($bytes) !== 16) {
            return '00000000-0000-4000-8000-000000000000';
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function clientTokenSeed(ClaudeMirrorToken $token): string
    {
        $tokenHash = is_string($token->token_hash) && $token->token_hash !== ''
            ? $token->token_hash
            : hash('sha256', (string) $token->session_key);

        return (string) ($token->getKey() ?? '0') . '|' . $tokenHash;
    }

    public function hmacSecret(): string
    {
        $appKey = (string) config('app.key', '');
        if ($appKey !== '') {
            return hash('sha256', 'claude-mirror|' . $appKey);
        }

        try {
            $stored = ClaudeMirrorSetting::getValue(self::SECRET_SETTING_KEY);
            if (is_string($stored) && $stored !== '') {
                return $stored;
            }
            $generated = bin2hex(random_bytes(32));
            ClaudeMirrorSetting::setValue(self::SECRET_SETTING_KEY, $generated);
            return $generated;
        } catch (\Throwable) {
            return hash('sha256', __DIR__);
        }
    }
}
