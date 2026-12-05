<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorSetting;

/**
 * Loads, validates, persists, and live-applies runtime overrides (transport, proxy,
 * artifacts mode, allowed hosts, and Redis) from claude_mirror_settings.
 */
class DynamicConfigService
{
    public const SETTINGS_KEY = 'runtime.overrides';

    private const MANAGED_KEYS = [
        'transport.driver',
        'transport.sidecar_url',
        'transport.impersonate',
        'http.proxy',
        'http.user_agent',
        'artifacts.mode',
        'artifacts.usercontent_domain',
        'artifacts.frame_domain',
        'allowed_hosts',
        'browser.block_telemetry',
        'pool.cooldown_seconds',
        'pool.max_concurrent_per_token',
        'redis.enabled',
        'redis.host',
        'redis.port',
    ];

    /** @var array<string, mixed> */
    protected array $baselineOverrides = [];

    /** @var array<int, string> */
    protected array $appliedKeys = [];

    public function ensureApplied(bool $forceReload = false): void
    {
        foreach (self::MANAGED_KEYS as $key) {
            if (!array_key_exists($key, $this->baselineOverrides)) {
                $this->baselineOverrides[$key] = config('claude-mirror.' . $key);
            }
        }

        $overrides = $this->readOverridesFromDatabase();
        if ($overrides === [] && $this->appliedKeys === [] && !$forceReload) {
            $this->configureRedisStore();
            return;
        }

        foreach ($this->appliedKeys as $previouslyApplied) {
            if (!array_key_exists($previouslyApplied, $overrides) && array_key_exists($previouslyApplied, $this->baselineOverrides)) {
                config(['claude-mirror.' . $previouslyApplied => $this->baselineOverrides[$previouslyApplied]]);
            }
        }

        $nextApplied = [];
        foreach ($overrides as $path => $value) {
            if (!array_key_exists($path, $this->baselineOverrides)) {
                $this->baselineOverrides[$path] = config('claude-mirror.' . $path);
            }
            config(['claude-mirror.' . $path => $value]);
            $nextApplied[] = (string) $path;
        }
        $this->appliedKeys = $nextApplied;

        $this->configureRedisStore();
    }

    /**
     * @return array<string, mixed>
     */
    public function readOverridesFromDatabase(): array
    {
        try {
            $row = ClaudeMirrorSetting::where('key', self::SETTINGS_KEY)->first();
            if (!$row || trim((string) $row->value) === '') {
                return [];
            }

            $decoded = json_decode((string) $row->value, true);
            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveOverrides(array $input): array
    {
        $next = $this->readOverridesFromDatabase();

        if (array_key_exists('transport_driver', $input) || array_key_exists('transport.driver', $input)) {
            $driver = strtolower(trim((string) ($input['transport_driver'] ?? $input['transport.driver'])));
            $next['transport.driver'] = in_array($driver, ['guzzle', 'sidecar'], true) ? $driver : 'guzzle';
        }

        if (array_key_exists('sidecar_url', $input) || array_key_exists('transport.sidecar_url', $input)) {
            $url = rtrim(trim((string) ($input['sidecar_url'] ?? $input['transport.sidecar_url'] ?? '')), '/');
            if ($url !== '') {
                $next['transport.sidecar_url'] = $url;
            }
        }

        if (array_key_exists('impersonate', $input) || array_key_exists('transport.impersonate', $input)) {
            $profile = trim((string) ($input['impersonate'] ?? $input['transport.impersonate'] ?? 'chrome'));
            $next['transport.impersonate'] = $profile !== '' ? $profile : 'chrome';
        }

        if (array_key_exists('http_proxy', $input) || array_key_exists('http.proxy', $input)) {
            $proxy = trim((string) ($input['http_proxy'] ?? $input['http.proxy'] ?? ''));
            $next['http.proxy'] = $proxy !== '' ? $proxy : null;
        }

        if (array_key_exists('user_agent', $input) || array_key_exists('http.user_agent', $input)) {
            $ua = trim((string) ($input['user_agent'] ?? $input['http.user_agent'] ?? ''));
            if ($ua !== '') {
                $next['http.user_agent'] = $ua;
            }
        }

        if (array_key_exists('artifacts_mode', $input) || array_key_exists('artifacts.mode', $input)) {
            $mode = strtolower(trim((string) ($input['artifacts_mode'] ?? $input['artifacts.mode'])));
            $next['artifacts.mode'] = in_array($mode, ['subpath', 'subdomain'], true) ? $mode : 'subpath';
        }

        if (array_key_exists('usercontent_domain', $input) || array_key_exists('artifacts.usercontent_domain', $input)) {
            $dom = strtolower(trim((string) ($input['usercontent_domain'] ?? $input['artifacts.usercontent_domain'] ?? '')));
            $next['artifacts.usercontent_domain'] = $dom;
        }

        if (array_key_exists('frame_domain', $input) || array_key_exists('artifacts.frame_domain', $input)) {
            $dom = strtolower(trim((string) ($input['frame_domain'] ?? $input['artifacts.frame_domain'] ?? '')));
            $next['artifacts.frame_domain'] = $dom;
        }

        if (array_key_exists('allowed_hosts', $input)) {
            $rawHosts = $input['allowed_hosts'];
            if (is_string($rawHosts)) {
                $rawHosts = array_values(array_filter(array_map('trim', explode(',', $rawHosts))));
            }
            $next['allowed_hosts'] = is_array($rawHosts) ? array_values(array_filter(array_map('strval', $rawHosts))) : [];
        }

        if (array_key_exists('redis_enabled', $input) || array_key_exists('redis.enabled', $input)) {
            $raw = strtolower(trim((string) ($input['redis_enabled'] ?? $input['redis.enabled'])));
            $next['redis.enabled'] = in_array($raw, ['enabled', 'disabled', 'auto'], true) ? $raw : 'auto';
        }

        if (array_key_exists('redis_host', $input) || array_key_exists('redis.host', $input)) {
            $host = trim((string) ($input['redis_host'] ?? $input['redis.host'] ?? ''));
            $next['redis.host'] = $host !== '' ? $host : null;
        }

        if (array_key_exists('redis_port', $input) || array_key_exists('redis.port', $input)) {
            $port = (int) ($input['redis_port'] ?? $input['redis.port']);
            $next['redis.port'] = max(1, min(65535, $port > 0 ? $port : 6379));
        }

        if (array_key_exists('block_telemetry', $input) || array_key_exists('browser.block_telemetry', $input)) {
            $rawToggle = $input['block_telemetry'] ?? $input['browser.block_telemetry'];
            $next['browser.block_telemetry'] = filter_var($rawToggle, FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('cooldown_seconds', $input) || array_key_exists('pool.cooldown_seconds', $input)) {
            $cooldown = (int) ($input['cooldown_seconds'] ?? $input['pool.cooldown_seconds']);
            $next['pool.cooldown_seconds'] = max(5, min(86400, $cooldown));
        }

        if (array_key_exists('max_concurrent_per_token', $input) || array_key_exists('pool.max_concurrent_per_token', $input)) {
            $maxConc = (int) ($input['max_concurrent_per_token'] ?? $input['pool.max_concurrent_per_token']);
            $next['pool.max_concurrent_per_token'] = max(1, min(100, $maxConc));
        }

        ClaudeMirrorSetting::setJson(self::SETTINGS_KEY, $next);
        $this->ensureApplied(true);

        return $next;
    }

    protected function configureRedisStore(): void
    {
        $enabled = strtolower(trim((string) config('claude-mirror.redis.enabled', 'auto')));
        if ($enabled === 'disabled') {
            return;
        }

        $host = config('claude-mirror.redis.host');
        $url = config('claude-mirror.redis.url');
        if (empty($host) && empty($url)) {
            if ($enabled !== 'enabled') {
                return;
            }
            $host = '127.0.0.1';
        }

        $client = (string) config('claude-mirror.redis.client', 'auto');
        if ($client === 'auto') {
            $client = extension_loaded('redis') ? 'phpredis' : 'predis';
        }

        config([
            'database.redis.claude_mirror' => [
                'client' => $client,
                'url' => $url,
                'host' => $host ?: '127.0.0.1',
                'password' => config('claude-mirror.redis.password'),
                'port' => (int) config('claude-mirror.redis.port', 6379),
                'database' => (int) config('claude-mirror.redis.database', 0),
            ],
            'cache.stores.claude_mirror_redis' => [
                'driver' => 'redis',
                'connection' => 'claude_mirror',
                'lock_connection' => 'claude_mirror',
            ],
        ]);
    }
}
