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
        protected ClaudeTransportInterface $transport
    ) {}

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
        if ($token->cf_clearance) {
            $parts[] = 'cf_clearance=' . $token->cf_clearance;
        }

        $reserved = [
            'sessionkey',
            'lastactiveorg',
            'cf_clearance',
            'claude_mirror_affinity',
            'claude_mirror_admin',
            'laravel_session',
            'xsrf-token',
        ];
        foreach ($extraCookies as $name => $value) {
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
