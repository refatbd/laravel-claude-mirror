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
 * signed token-affinity cookies, host allowlist enforcement, and origin resolution.
 */
class SecurityService
{
    public const ADMIN_COOKIE = 'claude_mirror_admin';
    public const AFFINITY_COOKIE = 'claude_mirror_affinity';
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

        return $response;
    }

    public function clearAdminCookieResponse(Response $response): Response
    {
        $response->headers->clearCookie(self::ADMIN_COOKIE, '/');
        return $response;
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

    public function isAllowedHost(?string $host): bool
    {
        $allowed = config('claude-mirror.allowed_hosts', []);
        if (!is_array($allowed) || $allowed === []) {
            return true;
        }

        if ($host === null || trim($host) === '') {
            return false;
        }

        $hostname = strtolower(explode(':', trim($host), 2)[0]);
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
            $ucDomain = strtolower(explode(':', trim((string) config('claude-mirror.artifacts.usercontent_domain', '')), 2)[0]);
            if ($ucDomain !== '' && $hostname === $ucDomain) {
                return true;
            }

            $frameDomain = strtolower(explode(':', trim((string) config('claude-mirror.artifacts.frame_domain', '')), 2)[0]);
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
        $proto = strtolower((string) ($request->headers->get('X-Forwarded-Proto') ?: $request->getScheme() ?: 'http'));
        $scheme = str_starts_with($proto, 'https') ? 'https' : 'http';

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
        $proto = strtolower((string) ($request->headers->get('X-Forwarded-Proto') ?: $request->getScheme() ?: 'http'));
        $scheme = str_starts_with($proto, 'https') ? 'https' : 'http';
        $host = trim((string) ($request->headers->get('X-Forwarded-Host') ?: $request->getHttpHost() ?: '127.0.0.1'));

        return $scheme . '://' . $host;
    }

    public function isSecureRequest(Request $request): bool
    {
        return $request->isSecure()
            || strtolower((string) $request->headers->get('X-Forwarded-Proto', '')) === 'https';
    }

    public function bearerToken(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            return trim($m[1]);
        }
        return null;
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

        // Set RFC 4122 version 4 and variant bits so client telemetry treats the ID as a valid UUIDv4.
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
