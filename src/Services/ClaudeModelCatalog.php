<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;

/**
 * Discovers live Claude.ai models from /api/bootstrap/{org_id}/app_start with MirrorCache
 * TTL caching, normalized aliases, and clean offline fallback defaults.
 */
class ClaudeModelCatalog
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    /** @var array<string, string> */
    private const ALIASES = [
        '' => self::DEFAULT_MODEL,
        'auto' => self::DEFAULT_MODEL,
        'default' => self::DEFAULT_MODEL,
        'claude' => self::DEFAULT_MODEL,
        'claude-latest' => self::DEFAULT_MODEL,
        'sonnet' => 'claude-sonnet-5-5',
        'claude-sonnet' => 'claude-sonnet-5-5',
        'haiku' => 'claude-haiku-5-5',
        'claude-haiku' => 'claude-haiku-5-5',
        'opus' => 'claude-opus-5-5',
        'claude-opus' => 'claude-opus-5-5',
        'fable' => 'claude-fable-5-2',
        'claude-fable' => 'claude-fable-5-2',
        'gpt-4o' => self::DEFAULT_MODEL,
        'gpt-4o-mini' => 'claude-haiku-5-5',
    ];

    public function __construct(
        protected ?ClaudeTransportInterface $transport = null,
        protected ?ClaudeClient $client = null,
        protected ?MirrorCache $cache = null
    ) {
        $this->cache ??= app()->bound(MirrorCache::class) ? app(MirrorCache::class) : new MirrorCache();
    }

    protected function transport(): ClaudeTransportInterface
    {
        return $this->transport ?? app(ClaudeTransportInterface::class);
    }

    protected function client(): ClaudeClient
    {
        return $this->client ?? app(ClaudeClient::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listModels(?ClaudeMirrorToken $token = null): array
    {
        if (!$token || !$token->org_id) {
            return $this->fallbackModels();
        }

        $ttl = max(0, (int) config('claude-mirror.cache.models_ttl', 120));
        $cacheKey = 'models:' . $token->org_id;

        if ($ttl > 0) {
            $cached = $this->cache?->get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }

        try {
            $upstream = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
            $res = $this->transport()->send('GET', $upstream . '/api/bootstrap/' . $token->org_id . '/app_start', [
                'headers' => $this->client()->buildCommonHeaders($token, '/new', [
                    'Accept' => 'application/json',
                ]),
                'proxy' => $token->proxy_url ?: config('claude-mirror.http.proxy'),
            ]);

            if ($res->statusCode() < 400 && $res->statusCode() !== 302) {
                $this->client()->captureEdgeCookiesFromHeaders($token, $res->headers());
            }

            if ($res->statusCode() >= 200 && $res->statusCode() < 300) {
                $decoded = json_decode($res->body(), true);
                if (is_array($decoded)) {
                    $parsed = $this->parseBootstrapModels($decoded);
                    if ($parsed !== []) {
                        if ($ttl > 0) {
                            $this->cache?->put($cacheKey, $parsed, $ttl);
                        }
                        return $parsed;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $this->fallbackModels();
    }

    public function resolveModel(?string $requested): string
    {
        $clean = strtolower(trim((string) $requested));
        if (array_key_exists($clean, self::ALIASES)) {
            return self::ALIASES[$clean];
        }

        return trim((string) $requested) !== '' ? trim((string) $requested) : self::DEFAULT_MODEL;
    }

    /**
     * @param array<string, mixed> $bootstrap
     * @return array<int, array<string, mixed>>
     */
    protected function parseBootstrapModels(array $bootstrap): array
    {
        $byId = [];

        $selectorGroups = is_array($bootstrap['model_selector_config'] ?? null)
            ? $bootstrap['model_selector_config']
            : [];
        foreach ($selectorGroups as $group) {
            if (!is_array($group) || !is_array($group['models'] ?? null)) {
                continue;
            }
            if (!in_array((string) ($group['id'] ?? ''), ['chat', 'code', ''], true)) {
                continue;
            }
            foreach ($group['models'] as $m) {
                if (!is_array($m) || empty($m['id']) || !is_string($m['id'])) {
                    continue;
                }
                $id = trim($m['id']);
                if (isset($byId[$id])) {
                    continue;
                }
                $byId[$id] = [
                    'id' => $id,
                    'name' => (string) ($m['name'] ?? $id),
                    'description' => (string) ($m['description'] ?? ''),
                    'section' => (string) ($m['section'] ?? 'main'),
                    'disabled' => (bool) ($m['disabled'] ?? false),
                    'minimum_tier' => (string) (($m['disabled_reason']['required_plan'] ?? '') ?: 'free'),
                    'hard_limit' => isset($m['hard_limit']) ? (int) $m['hard_limit'] : null,
                    'capabilities' => is_array($m['capabilities'] ?? null) ? $m['capabilities'] : [],
                ];
            }
        }

        $avail = $bootstrap['claude_ai_available_models']['models'] ?? [];
        if (is_array($avail)) {
            foreach ($avail as $entry) {
                if (!is_array($entry) || empty($entry['model_id']) || !is_string($entry['model_id'])) {
                    continue;
                }
                $id = trim($entry['model_id']);
                $minTier = (string) ($entry['minimum_tier'] ?? 'free');
                if (isset($byId[$id])) {
                    $byId[$id]['minimum_tier'] = $minTier;
                    continue;
                }
                $byId[$id] = [
                    'id' => $id,
                    'name' => $id,
                    'description' => '',
                    'section' => 'main',
                    'disabled' => false,
                    'minimum_tier' => $minTier,
                    'hard_limit' => null,
                    'capabilities' => [],
                ];
            }
        }

        $models = array_values($byId);
        usort($models, static function (array $a, array $b): int {
            $aDis = !empty($a['disabled']) ? 1 : 0;
            $bDis = !empty($b['disabled']) ? 1 : 0;
            if ($aDis !== $bDis) {
                return $aDis <=> $bDis;
            }
            $aDef = ($a['id'] ?? '') === self::DEFAULT_MODEL ? 0 : 1;
            $bDef = ($b['id'] ?? '') === self::DEFAULT_MODEL ? 0 : 1;
            return $aDef <=> $bDef;
        });

        return $models;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fallbackModels(): array
    {
        return [
            ['id' => 'claude-sonnet-5-5', 'name' => 'Sonnet 5.5', 'description' => 'Balanced intelligence and speed', 'section' => 'main', 'disabled' => false, 'minimum_tier' => 'free', 'capabilities' => ['mm_images' => true, 'mm_pdf' => true, 'web_search' => true]],
            ['id' => 'claude-haiku-5-5', 'name' => 'Haiku 5.5', 'description' => 'Fastest for quick answers', 'section' => 'main', 'disabled' => false, 'minimum_tier' => 'free', 'capabilities' => ['mm_images' => true, 'mm_pdf' => true, 'web_search' => true]],
            ['id' => 'claude-sonnet-5', 'name' => 'Sonnet 5', 'description' => 'Previous generation balanced Claude', 'section' => 'overflow', 'disabled' => false, 'minimum_tier' => 'free', 'capabilities' => ['mm_images' => true, 'mm_pdf' => true]],
            ['id' => 'claude-sonnet-4-6', 'name' => 'Sonnet 4.6', 'description' => 'Claude 4.6 Sonnet', 'section' => 'overflow', 'disabled' => false, 'minimum_tier' => 'free', 'capabilities' => ['mm_images' => true, 'mm_pdf' => true]],
            ['id' => 'claude-haiku-4-5-20251001', 'name' => 'Haiku 4.5', 'description' => 'Claude 4.5 Haiku', 'section' => 'overflow', 'disabled' => false, 'minimum_tier' => 'free', 'capabilities' => ['mm_images' => true]],
            ['id' => 'claude-opus-5-5', 'name' => 'Opus 5.5', 'description' => 'Complex reasoning and coding (Pro+)', 'section' => 'main', 'disabled' => false, 'minimum_tier' => 'pro', 'capabilities' => ['mm_images' => true, 'mm_pdf' => true, 'web_search' => true]],
            ['id' => 'claude-fable-5-2', 'name' => 'Fable 5.2', 'description' => 'Highest capability flagship (Pro+/Max)', 'section' => 'main', 'disabled' => false, 'minimum_tier' => 'pro', 'capabilities' => ['mm_images' => true, 'mm_pdf' => true, 'web_search' => true]],
        ];
    }
}
