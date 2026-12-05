<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTokenPoolInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;

/**
 * Manages Claude.ai sessionKey pooling with org_id affinity so org-scoped conversations
 * always route to the owning account while supporting least-busy/round-robin selection.
 */
class ClaudeTokenPoolManager implements ClaudeTokenPoolInterface
{
    public function __construct(
        protected ClaudeTokenInputParser $parser,
        protected FailureTracker $failures,
        protected ?MirrorCache $cache = null
    ) {
        $this->cache ??= new MirrorCache();
    }

    public function acquire(?string $preferredTokenId = null, ?string $orgId = null): ?ClaudeMirrorToken
    {
        $this->releaseExpiredCooldowns();
        $this->syncStaticEnvTokens();

        $maxConcurrent = config('claude-mirror.pool.enforce_token_concurrency', true)
            ? max(1, (int) config('claude-mirror.pool.max_concurrent_per_token', 5))
            : null;
        $strategy = (string) config('claude-mirror.pool.strategy', 'least_busy');
        $orgScoped = $orgId !== null && trim($orgId) !== '';
        $cleanOrgId = $orgScoped ? trim((string) $orgId) : null;

        if ($preferredTokenId !== null && $preferredTokenId !== '' && ctype_digit($preferredTokenId)) {
            $preferred = ClaudeMirrorToken::find((int) $preferredTokenId);
            if ($preferred
                && (!$orgScoped || $this->tokenSupportsOrg($preferred, (string) $cleanOrgId))
                && $preferred->isHealthy()
                && $preferred->tryAcquireSlot($maxConcurrent)) {
                return $preferred;
            }
        }

        $baseQuery = fn () => ClaudeMirrorToken::whereIn('status', ['active', 'cooldown'])
            ->where(function ($q): void {
                $q->whereNull('cooldown_until')
                    ->orWhere('cooldown_until', '<=', Carbon::now());
            })
            ->when($maxConcurrent !== null, static fn ($q) => $q->where('active_requests', '<', $maxConcurrent));

        if ($orgScoped) {
            $primaryCandidates = $this->orderCandidates($baseQuery()->where('org_id', $cleanOrgId)->get(), $strategy);
            foreach ($primaryCandidates as $candidate) {
                if ($candidate->tryAcquireSlot($maxConcurrent)) {
                    return $candidate;
                }
            }

            $allCandidates = $this->orderCandidates($baseQuery()->get(), $strategy)
                ->filter(fn (ClaudeMirrorToken $token): bool => $this->tokenSupportsOrg($token, (string) $cleanOrgId));

            foreach ($allCandidates as $candidate) {
                if ($candidate->tryAcquireSlot($maxConcurrent)) {
                    return $candidate;
                }
            }

            return null;
        }

        $candidates = $this->orderCandidates($baseQuery()->get(), $strategy);

        foreach ($candidates as $candidate) {
            if ($candidate->tryAcquireSlot($maxConcurrent)) {
                return $candidate;
            }
        }

        return null;
    }

    public function release(ClaudeMirrorToken $token, bool $success = true, ?int $statusCode = null, ?string $errorMessage = null): void
    {
        $cooldownSeconds = null;
        if (!$success && in_array($statusCode, [301, 302, 303, 307, 308, 401, 403, 429], true)) {
            $cooldownSeconds = max(5, (int) config('claude-mirror.pool.cooldown_seconds', 60));
        }

        $safeError = $errorMessage !== null ? $this->failures->redactSecrets($errorMessage) : null;
        $token->releaseSlot($success, $cooldownSeconds, $safeError);
    }

    public function primaryOrgId(): ?string
    {
        $this->syncStaticEnvTokens();

        $active = ClaudeMirrorToken::where('status', 'active')
            ->whereNotNull('org_id')
            ->orderByDesc('last_used_at')
            ->orderBy('id')
            ->first();

        if ($active && $active->org_id) {
            return $active->org_id;
        }

        $any = ClaudeMirrorToken::whereNotNull('org_id')->orderBy('id')->first();
        return $any?->org_id;
    }

    /**
     * @return array{total: int, active: int, cooldown: int, disabled: int, active_requests: int, total_requests: int}
     */
    public function getPoolStats(): array
    {
        $tokens = ClaudeMirrorToken::all();

        return [
            'total' => $tokens->count(),
            'active' => $tokens->where('status', 'active')->count(),
            'cooldown' => $tokens->where('status', 'cooldown')->count(),
            'disabled' => $tokens->whereIn('status', ['disabled', 'expired'])->count(),
            'active_requests' => (int) $tokens->sum('active_requests'),
            'total_requests' => (int) $tokens->sum('total_requests'),
        ];
    }

    public function resetCounters(): void
    {
        ClaudeMirrorToken::query()->update([
            'active_requests' => 0,
            'consecutive_errors' => 0,
            'cooldown_until' => null,
            'last_error' => null,
        ]);

        ClaudeMirrorToken::where('status', 'cooldown')->update(['status' => 'active']);
    }

    protected function releaseExpiredCooldowns(): void
    {
        ClaudeMirrorToken::where('status', 'cooldown')
            ->whereNotNull('cooldown_until')
            ->where('cooldown_until', '<=', Carbon::now())
            ->update([
                'status' => 'active',
                'cooldown_until' => null,
            ]);
    }

    protected function syncStaticEnvTokens(): void
    {
        $rawList = config('claude-mirror.pool.static_session_keys', []);
        if (!is_array($rawList) || $rawList === []) {
            return;
        }

        foreach ($rawList as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            try {
                $parsed = $this->parser->parse($raw);
            } catch (\Throwable) {
                continue;
            }

            $hash = hash('sha256', $parsed['session_key']);
            if (ClaudeMirrorToken::where('token_hash', $hash)->exists()) {
                continue;
            }

            ClaudeMirrorToken::create([
                'name' => 'Env Session Key',
                'session_key' => $parsed['session_key'],
                'cf_clearance' => $parsed['cf_clearance'],
                'org_id' => $parsed['org_id'],
                'status' => 'active',
            ]);
        }
    }

    /**
     * @param Collection<int, ClaudeMirrorToken> $tokens
     * @return Collection<int, ClaudeMirrorToken>
     */
    protected function orderCandidates(Collection $tokens, string $strategy): Collection
    {
        if ($strategy === 'random') {
            return $tokens->shuffle()->values();
        }

        if ($strategy === 'round_robin') {
            return $tokens->sortBy([
                ['last_used_at', 'asc'],
                ['active_requests', 'asc'],
                ['id', 'asc'],
            ])->values();
        }

        return $tokens->sortBy([
            ['active_requests', 'asc'],
            ['consecutive_errors', 'asc'],
            ['last_used_at', 'asc'],
            ['id', 'asc'],
        ])->values();
    }

    protected function tokenSupportsOrg(ClaudeMirrorToken $token, string $orgId): bool
    {
        if ($token->org_id === $orgId) {
            return true;
        }

        $meta = $token->account_meta;
        if (!is_array($meta) || !is_array($meta['organizations'] ?? null)) {
            return false;
        }

        foreach ($meta['organizations'] as $org) {
            if (is_array($org) && (($org['uuid'] ?? $org['id'] ?? null) === $orgId)) {
                return true;
            }
        }

        return false;
    }
}
