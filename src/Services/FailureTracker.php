<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Illuminate\Support\Str;
use Refatbd\LaravelClaudeMirror\Exceptions\TokenPoolExhaustedException;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorSetting;

/**
 * Records sanitized failure diagnostics (redacting all Claude session keys, cf_clearance,
 * and authorization tokens) for /claude-mirror/admin inspection.
 */
class FailureTracker
{
    private const STORAGE_KEY = 'failure_tracker_recent';
    private const CACHE_KEY = 'failures:recent';
    private const MAX_ENTRIES = 15;

    public function __construct(
        protected ?MirrorCache $cache = null
    ) {
        $this->cache = $cache ?? new MirrorCache();
    }

    public function record(string $code, ?string $requestId = null, ?string $protocolCategory = null, ?string $summary = null): void
    {
        try {
            $entries = $this->recent();
            array_unshift($entries, [
                'time' => now()->toIso8601String(),
                'code' => $code,
                'requestId' => $requestId ?: (string) Str::uuid(),
                'protocolCategory' => $protocolCategory,
                'summary' => $summary !== null ? $this->redactSecrets($summary) : null,
            ]);
            $trimmed = array_slice($entries, 0, self::MAX_ENTRIES);
            $this->cache->put(self::CACHE_KEY, $trimmed, 3600);
            ClaudeMirrorSetting::setJson(self::STORAGE_KEY, $trimmed);
        } catch (\Throwable) {
            // Diagnostics persistence must never break a live response.
        }
    }

    /**
     * @return array<int, array{time: string, code: string, requestId: string, protocolCategory: ?string, summary: ?string}>
     */
    public function recent(): array
    {
        $cached = $this->cache->get(self::CACHE_KEY);
        if (is_array($cached)) {
            return array_values(array_filter($cached, static fn ($row): bool => is_array($row) && isset($row['code'])));
        }

        $raw = ClaudeMirrorSetting::getJson(self::STORAGE_KEY, []);
        $filtered = array_values(array_filter($raw, static fn ($row): bool => is_array($row) && isset($row['code'])));
        $this->cache->put(self::CACHE_KEY, $filtered, 3600);
        return $filtered;
    }

    public function clear(): void
    {
        $this->cache->forget(self::CACHE_KEY);
        ClaudeMirrorSetting::setJson(self::STORAGE_KEY, []);
    }

    public function redactSecrets(string $text): string
    {
        $lower = strtolower($text);
        if (str_contains($lower, '<html') && (str_contains($lower, 'just a moment') || str_contains($lower, 'challenges.cloudflare.com'))) {
            return 'Cloudflare challenge HTML (HTTP 403) — enable curl_cffi Sidecar relay or attach cf_clearance cookie.';
        }

        $clean = ClaudeUrlRewriter::scrubSecretTokens($text);
        if (str_contains($clean, '<') && str_contains($clean, '>')) {
            $stripped = trim(preg_replace('/\s+/', ' ', strip_tags($clean)) ?? $clean);
            if ($stripped !== '') {
                $clean = $stripped;
            }
        }

        return mb_strimwidth($clean, 0, 500, '…');
    }

    public function classifyProtocolFailure(\Throwable $error): ?string
    {
        $msg = strtolower($error->getMessage());

        if ($error instanceof TokenPoolExhaustedException) {
            return 'no_healthy_token';
        }
        if ($error instanceof UpstreamRequestException) {
            $status = $error->getCode();
            if ($status === 401) {
                return 'upstream_unauthorized';
            }
            if ($status === 403 || $status === 302 || str_contains($msg, 'just a moment')) {
                return 'upstream_cf_or_auth_blocked';
            }
            if ($status === 429) {
                return 'upstream_rate_limited';
            }
            return 'upstream_http_' . $status;
        }
        if (str_contains($msg, 'sse') || str_contains($msg, 'stream')) {
            return 'stream_parse_error';
        }

        return null;
    }
}
