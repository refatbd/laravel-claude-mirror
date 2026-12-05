<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;

/**
 * Handles Claude.ai protocol metadata discovery (/api/organizations), plan detection,
 * and upstream cookie/header construction.
 */
class ClaudeClient
{
    public function __construct(
        protected ClaudeTransportInterface $transport,
        protected ?MirrorCache $cache = null
    ) {
        $this->cache ??= app()->bound(MirrorCache::class) ? app(MirrorCache::class) : new MirrorCache();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchOrganizations(
        string $sessionKey,
        ?string $cfClearance = null,
        ?string $userAgent = null,
        ?string $proxyUrl = null
    ): array {
        $upstream = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $cookies = ['sessionKey=' . trim($sessionKey)];
        if ($cfClearance !== null && trim($cfClearance) !== '') {
            $cookies[] = 'cf_clearance=' . trim($cfClearance);
        }
        foreach ($this->getCachedCfCookiesForSessionKey($sessionKey) as $cName => $cVal) {
            if (strtolower($cName) === 'cf_clearance' && $cfClearance !== null && trim($cfClearance) !== '') {
                continue;
            }
            $cookies[] = $cName . '=' . $cVal;
        }

        $response = $this->transport->send('GET', $upstream . '/api/organizations', [
            'headers' => [
                'Accept' => 'application/json',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Cookie' => implode('; ', $cookies),
                'Origin' => $upstream,
                'Referer' => $upstream . '/new',
                'User-Agent' => $userAgent ?: (string) config('claude-mirror.http.user_agent'),
            ],
            'proxy' => $proxyUrl,
        ]);

        if ($response->statusCode() < 400 && $response->statusCode() !== 302) {
            $this->captureEdgeCookiesForSessionKey($sessionKey, $response->headers());
        }

        if ($response->statusCode() >= 400 || $response->statusCode() === 302) {
            throw UpstreamRequestException::fromStatus($response->statusCode(), $response->body());
        }

        $decoded = json_decode($response->body(), true);
        if (!is_array($decoded) || $decoded === []) {
            throw new UpstreamRequestException('Claude.ai returned an empty or invalid organizations payload.', 502);
        }

        $orgs = [];
        foreach ($decoded as $item) {
            if (is_array($item) && !empty($item['uuid']) && is_string($item['uuid'])) {
                $orgs[] = $item;
            }
        }

        if ($orgs === []) {
            throw new UpstreamRequestException('No organization UUID found in Claude.ai /api/organizations response.', 502);
        }

        return $orgs;
    }

    /**
     * @param array<int, array<string, mixed>> $organizations
     * @return array<string, mixed>|null
     */
    public function selectPreferredOrganization(array $organizations): ?array
    {
        if ($organizations === []) {
            return null;
        }

        $scored = [];
        foreach ($organizations as $idx => $org) {
            if (!is_array($org) || empty($org['uuid'])) {
                continue;
            }
            $scored[] = [
                'score' => $this->scoreOrganization($org),
                'idx' => $idx,
                'org' => $org,
            ];
        }

        if ($scored === []) {
            return null;
        }

        usort($scored, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'] ?: $a['idx'] <=> $b['idx'];
        });

        return $scored[0]['org'];
    }

    /**
     * @param array<string, mixed> $org
     */
    public function inferPlanType(array $org): string
    {
        $caps = array_map(
            static fn ($c): string => strtolower((string) $c),
            is_array($org['capabilities'] ?? null) ? $org['capabilities'] : []
        );
        $joined = implode(' ', $caps) . ' ' . strtolower((string) ($org['billing_type'] ?? ''));

        if (str_contains($joined, 'max')) {
            return 'max';
        }
        if (str_contains($joined, 'enterprise')) {
            return 'enterprise';
        }
        if (str_contains($joined, 'team') || str_contains($joined, 'raven')) {
            return 'team';
        }
        if (str_contains($joined, 'pro')) {
            return 'pro';
        }

        return 'free';
    }

    /**
     * @param array<string, string> $extraCookies
     */
    public function buildUpstreamCookieHeader(ClaudeMirrorToken $token, ?string $orgOverride = null, array $extraCookies = []): string
    {
        $parts = [];
        if ($token->session_key) {
            $parts[] = 'sessionKey=' . $token->session_key;
        }
        $orgId = $orgOverride ?: $token->org_id;
        if (is_string($orgId) && trim($orgId) !== '') {
            $parts[] = 'lastActiveOrg=' . trim($orgId);
        }
        $cachedCf = $this->getCachedCfCookies($token);
        if ($token->cf_clearance) {
            $parts[] = 'cf_clearance=' . $token->cf_clearance;
        } elseif (!empty($cachedCf['cf_clearance'])) {
            $parts[] = 'cf_clearance=' . $cachedCf['cf_clearance'];
        }

        $reserved = [
            'sessionkey',
            'lastactiveorg',
            'cf_clearance',
            'claude_mirror_affinity',
            'claude_mirror_admin',
            'claude_mirror_control',
            'laravel_session',
            'xsrf-token',
        ];
        $mergedExtras = $this->mergeCachedCfCookies($token, $extraCookies);
        foreach ($mergedExtras as $name => $value) {
            $cleanName = trim((string) $name);
            if ($cleanName === '' || in_array(strtolower($cleanName), $reserved, true)) {
                continue;
            }
            if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $cleanName) !== 1) {
                continue;
            }
            $cleanValue = str_replace(["\r", "\n", ';'], '', trim((string) $value));
            if ($cleanValue === '') {
                continue;
            }
            $parts[] = $cleanName . '=' . $cleanValue;
        }

        return implode('; ', $parts);
    }

    public function hasCachedEdgeCookies(ClaudeMirrorToken $token): bool
    {
        return $this->getCachedCfCookies($token) !== [];
    }

    public function clearEdgeCookiesCache(ClaudeMirrorToken $token): void
    {
        if (!$this->cache) {
            return;
        }

        $tokenId = $token->getKey();
        if ($tokenId) {
            $this->cache->forget('cf_cookies:' . $tokenId);
        }

        $sessionKey = trim((string) ($token->session_key ?? ''));
        if ($sessionKey !== '') {
            $this->cache->forget('cf_cookies_sk:' . hash('sha256', $sessionKey));
        }
    }

    /**
     * Captures non-secret Cloudflare continuity cookies (__cf_bm, _cfuvid, __cfruid, cf_clearance)
     * from upstream Set-Cookie headers so pure-PHP Guzzle requests preserve CF session state across turns.
     *
     * @param array<string, array<int, string>|string> $responseHeaders
     */
    public function captureEdgeCookiesFromHeaders(ClaudeMirrorToken $token, array $responseHeaders): void
    {
        $tokenId = $token->getKey() ? (string) $token->getKey() : null;
        $sessionKey = trim((string) ($token->session_key ?? ''));
        if ($tokenId === null && $sessionKey === '') {
            return;
        }

        $this->captureEdgeCookiesInternal(
            $responseHeaders,
            $tokenId,
            $sessionKey !== '' ? $sessionKey : null,
            !empty($token->cf_clearance)
        );
    }

    /**
     * @param array<string, array<int, string>|string> $responseHeaders
     */
    public function captureEdgeCookiesForSessionKey(string $sessionKey, array $responseHeaders, ?string $tokenId = null): void
    {
        $cleanSk = trim($sessionKey);
        if ($cleanSk === '' && $tokenId === null) {
            return;
        }

        $this->captureEdgeCookiesInternal($responseHeaders, $tokenId, $cleanSk !== '' ? $cleanSk : null, false);
    }

    /**
     * @param array<string, array<int, string>|string> $responseHeaders
     */
    protected function captureEdgeCookiesInternal(
        array $responseHeaders,
        ?string $tokenId,
        ?string $sessionKey,
        bool $preserveExistingClearance
    ): void {
        $rawSetCookies = [];
        foreach ($responseHeaders as $name => $values) {
            if (strtolower((string) $name) === 'set-cookie') {
                foreach ((array) $values as $v) {
                    $rawSetCookies[] = (string) $v;
                }
            }
        }

        if ($rawSetCookies === [] || !$this->cache) {
            return;
        }

        $allowed = ['__cf_bm', '_cfuvid', '__cfruid', 'cf_clearance'];
        $existing = [];
        if ($tokenId !== null) {
            $storedById = $this->cache->get('cf_cookies:' . $tokenId, []);
            if (is_array($storedById)) {
                $existing = $storedById;
            }
        }
        if ($sessionKey !== null) {
            $storedBySk = $this->getCachedCfCookiesForSessionKey($sessionKey);
            $existing = array_merge($storedBySk, $existing);
        }

        $updated = false;
        foreach ($rawSetCookies as $line) {
            $firstPart = explode(';', $line, 2)[0];
            if (!str_contains($firstPart, '=')) {
                continue;
            }
            [$cName, $cVal] = explode('=', $firstPart, 2);
            $cName = trim($cName);
            $cVal = trim($cVal);
            if ($cName === '' || $cVal === '' || !in_array(strtolower($cName), $allowed, true)) {
                continue;
            }
            if (strtolower($cName) === 'cf_clearance' && $preserveExistingClearance) {
                continue;
            }
            $existing[$cName] = $cVal;
            $updated = true;
        }

        if ($updated) {
            if ($tokenId !== null) {
                $this->cache->put('cf_cookies:' . $tokenId, $existing, 1500);
            }
            if ($sessionKey !== null) {
                $this->cache->put('cf_cookies_sk:' . hash('sha256', $sessionKey), $existing, 1500);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    protected function getCachedCfCookiesForSessionKey(string $sessionKey): array
    {
        $cleanSk = trim($sessionKey);
        if ($cleanSk === '' || !$this->cache) {
            return [];
        }

        $stored = $this->cache->get('cf_cookies_sk:' . hash('sha256', $cleanSk), []);
        return $this->sanitizeCachedCookies($stored);
    }

    /**
     * @return array<string, string>
     */
    protected function sanitizeCachedCookies(mixed $stored): array
    {
        if (!is_array($stored)) {
            return [];
        }

        $clean = [];
        foreach ($stored as $k => $v) {
            if (is_string($k) && is_string($v) && $v !== '') {
                $clean[$k] = $v;
            }
        }

        return $clean;
    }

    /**
     * @param array<string, string> $extraCookies
     * @return array<string, string>
     */
    protected function mergeCachedCfCookies(ClaudeMirrorToken $token, array $extraCookies): array
    {
        $cached = $this->getCachedCfCookies($token);
        if ($cached === []) {
            return $extraCookies;
        }

        $out = $cached;
        foreach ($extraCookies as $k => $v) {
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    protected function getCachedCfCookies(ClaudeMirrorToken $token): array
    {
        if (!$this->cache) {
            return [];
        }

        $merged = [];
        $sessionKey = trim((string) ($token->session_key ?? ''));
        if ($sessionKey !== '') {
            $merged = $this->getCachedCfCookiesForSessionKey($sessionKey);
        }

        $tokenId = $token->getKey();
        if ($tokenId) {
            $storedById = $this->cache->get('cf_cookies:' . $tokenId, []);
            $merged = array_merge($merged, $this->sanitizeCachedCookies($storedById));
        }

        return $merged;
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    public function buildCommonHeaders(ClaudeMirrorToken $token, ?string $refererPath = null, array $extra = []): array
    {
        $upstream = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $path = $refererPath ? '/' . ltrim($refererPath, '/') : '/new';

        $headers = [
            'Cookie' => $this->buildUpstreamCookieHeader($token),
            'User-Agent' => $token->user_agent ?: (string) config('claude-mirror.http.user_agent'),
            'Accept-Language' => 'en-US,en;q=0.9',
            'Origin' => $upstream,
            'Referer' => $upstream . $path,
            'anthropic-client-platform' => 'web_claude_ai',
            'anthropic-client-version' => '1.0.0',
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-origin',
        ];

        return array_merge($headers, $extra);
    }

    /**
     * @param array<string, mixed> $org
     */
    protected function scoreOrganization(array $org): int
    {
        $caps = array_map(
            static fn ($c): string => strtolower((string) $c),
            is_array($org['capabilities'] ?? null) ? $org['capabilities'] : []
        );

        $score = 0;
        if (in_array('chat', $caps, true)) {
            $score += 100;
        }
        $joined = implode(' ', $caps)
            . ' ' . strtolower((string) ($org['billing_type'] ?? ''))
            . ' ' . strtolower((string) ($org['rate_limit_tier'] ?? ''));
        if (str_contains($joined, 'max')) {
            $score += 50;
        } elseif (str_contains($joined, 'pro')) {
            $score += 40;
        } elseif (str_contains($joined, 'team') || str_contains($joined, 'raven') || str_contains($joined, 'enterprise')) {
            $score += 35;
        }

        if ($caps === ['api']) {
            $score -= 50;
        }

        return $score;
    }
}
