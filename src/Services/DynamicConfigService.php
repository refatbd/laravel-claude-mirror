<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorSetting;

/**
 * Loads, validates, persists, and live-applies runtime overrides (transport, proxy,
 * artifacts mode, allowed hosts, Redis, server, pool, CORS, and rate limiting) from claude_mirror_settings.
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
        'http.timeout',
        'http.read_timeout',
        'artifacts.mode',
        'artifacts.usercontent_domain',
        'artifacts.frame_domain',
        'allowed_hosts',
        'browser.block_telemetry',
        'pool.strategy',
        'pool.cooldown_seconds',
        'pool.max_concurrent_per_token',
        'redis.enabled',
        'redis.client',
        'redis.url',
        'redis.host',
        'redis.port',
        'redis.password',
        'redis.database',
        'redis.persistent',
        'cache.store',
        'cache.models_ttl',
        'cache.assets_in_redis',
        'server.platform',
        'server.trust_proxies',
        'server.trusted_proxies',
        'server.force_https',
        'server.stream_max_execution_time',
        'server.disable_output_compression',
        'cors.enabled',
        'cors.allowed_origins',
        'rate_limit.enabled',
        'rate_limit.max_attempts',
        'rate_limit.decay_seconds',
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
            $next['transport.driver'] = in_array($driver, ['guzzle', 'php_stream', 'sidecar'], true) ? $driver : 'guzzle';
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

        if (array_key_exists('http_timeout', $input) || array_key_exists('http.timeout', $input)) {
            $t = (int) ($input['http_timeout'] ?? $input['http.timeout']);
            $next['http.timeout'] = max(5, min(3600, $t));
        }

        if (array_key_exists('http_read_timeout', $input) || array_key_exists('http.read_timeout', $input)) {
            $rt = (int) ($input['http_read_timeout'] ?? $input['http.read_timeout']);
            $next['http.read_timeout'] = max(5, min(3600, $rt));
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

        if (array_key_exists('block_telemetry', $input) || array_key_exists('browser.block_telemetry', $input)) {
            $rawToggle = $input['block_telemetry'] ?? $input['browser.block_telemetry'];
            $next['browser.block_telemetry'] = filter_var($rawToggle, FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('pool_strategy', $input) || array_key_exists('pool.strategy', $input)) {
            $strat = strtolower(trim((string) ($input['pool_strategy'] ?? $input['pool.strategy'])));
            $next['pool.strategy'] = in_array($strat, ['least_busy', 'round_robin', 'random'], true) ? $strat : 'least_busy';
        }

        if (array_key_exists('cooldown_seconds', $input) || array_key_exists('pool.cooldown_seconds', $input)) {
            $cooldown = (int) ($input['cooldown_seconds'] ?? $input['pool.cooldown_seconds']);
            $next['pool.cooldown_seconds'] = max(5, min(86400, $cooldown));
        }

        if (array_key_exists('max_concurrent_per_token', $input) || array_key_exists('pool.max_concurrent_per_token', $input)) {
            $maxConc = (int) ($input['max_concurrent_per_token'] ?? $input['pool.max_concurrent_per_token']);
            $next['pool.max_concurrent_per_token'] = max(1, min(100, $maxConc));
        }

        if (array_key_exists('redis_enabled', $input) || array_key_exists('redis.enabled', $input)) {
            $next['redis.enabled'] = $this->normalizeTriState($input['redis_enabled'] ?? $input['redis.enabled']);
        }

        if (array_key_exists('redis_client', $input) || array_key_exists('redis.client', $input)) {
            $client = strtolower(trim((string) ($input['redis_client'] ?? $input['redis.client'])));
            $next['redis.client'] = in_array($client, ['auto', 'phpredis', 'predis'], true) ? $client : 'auto';
        }

        $urlUpdated = array_key_exists('redis_url', $input) || array_key_exists('redis.url', $input);
        if ($urlUpdated) {
            $url = trim((string) ($input['redis_url'] ?? $input['redis.url'] ?? ''));
            $next['redis.url'] = $url !== '' ? $url : null;
        }

        $hostOrPortUpdated = array_key_exists('redis_host', $input)
            || array_key_exists('redis.host', $input)
            || array_key_exists('redis_port', $input)
            || array_key_exists('redis.port', $input);
        if ($hostOrPortUpdated && !$urlUpdated) {
            $next['redis.url'] = null;
        }

        if (array_key_exists('redis_host', $input) || array_key_exists('redis.host', $input)) {
            $host = trim((string) ($input['redis_host'] ?? $input['redis.host'] ?? ''));
            $next['redis.host'] = $host !== '' ? $host : null;
        }

        if (array_key_exists('redis_port', $input) || array_key_exists('redis.port', $input)) {
            $port = (int) ($input['redis_port'] ?? $input['redis.port']);
            $next['redis.port'] = max(1, min(65535, $port > 0 ? $port : 6379));
        }

        if (!empty($input['clear_redis_password'])) {
            $next['redis.password'] = null;
        } elseif (array_key_exists('redis_password', $input) || array_key_exists('redis.password', $input)) {
            $pw = (string) ($input['redis_password'] ?? $input['redis.password'] ?? '');
            if ($pw !== '') {
                $next['redis.password'] = $pw;
            }
        }

        if (array_key_exists('redis_database', $input) || array_key_exists('redis.database', $input)) {
            $next['redis.database'] = max(0, min(15, (int) ($input['redis_database'] ?? $input['redis.database'])));
        }

        if (array_key_exists('redis_persistent', $input) || array_key_exists('redis.persistent', $input)) {
            $next['redis.persistent'] = filter_var($input['redis_persistent'] ?? $input['redis.persistent'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('cache_store', $input) || array_key_exists('cache.store', $input)) {
            $store = trim((string) ($input['cache_store'] ?? $input['cache.store'] ?? ''));
            $next['cache.store'] = $store !== '' ? $store : null;
        }

        if (array_key_exists('cache_models_ttl', $input) || array_key_exists('cache.models_ttl', $input)) {
            $next['cache.models_ttl'] = max(0, min(86400, (int) ($input['cache_models_ttl'] ?? $input['cache.models_ttl'])));
        }

        if (array_key_exists('cache_assets_in_redis', $input) || array_key_exists('cache.assets_in_redis', $input)) {
            $next['cache.assets_in_redis'] = filter_var($input['cache_assets_in_redis'] ?? $input['cache.assets_in_redis'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('server_platform', $input) || array_key_exists('server.platform', $input)) {
            $platform = strtolower(trim((string) ($input['server_platform'] ?? $input['server.platform'])));
            $allowed = ['auto', 'apache', 'webuzo', 'nginx', 'litespeed', 'openlitespeed', 'caddy', 'frankenphp', 'octane'];
            $next['server.platform'] = in_array($platform, $allowed, true) ? $platform : 'auto';
        }

        if (array_key_exists('server_trust_proxies', $input) || array_key_exists('server.trust_proxies', $input)) {
            $next['server.trust_proxies'] = filter_var($input['server_trust_proxies'] ?? $input['server.trust_proxies'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('server_trusted_proxies', $input) || array_key_exists('server.trusted_proxies', $input)) {
            $tp = trim((string) ($input['server_trusted_proxies'] ?? $input['server.trusted_proxies'] ?? '*'));
            $next['server.trusted_proxies'] = $tp !== '' ? $tp : '*';
        }

        if (array_key_exists('server_force_https', $input) || array_key_exists('server.force_https', $input)) {
            $fh = strtolower(trim((string) ($input['server_force_https'] ?? $input['server.force_https'] ?? 'auto')));
            $next['server.force_https'] = match ($fh) {
                '1', 'true', 'on', 'yes', 'https' => true,
                '0', 'false', 'off', 'no', 'http' => false,
                default => null,
            };
        }

        if (array_key_exists('server_stream_max_execution_time', $input) || array_key_exists('server.stream_max_execution_time', $input)) {
            $next['server.stream_max_execution_time'] = max(0, min(3600, (int) ($input['server_stream_max_execution_time'] ?? $input['server.stream_max_execution_time'])));
        }

        if (array_key_exists('server_disable_output_compression', $input) || array_key_exists('server.disable_output_compression', $input)) {
            $next['server.disable_output_compression'] = filter_var($input['server_disable_output_compression'] ?? $input['server.disable_output_compression'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('cors_enabled', $input) || array_key_exists('cors.enabled', $input)) {
            $next['cors.enabled'] = filter_var($input['cors_enabled'] ?? $input['cors.enabled'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('cors_allowed_origins', $input) || array_key_exists('cors.allowed_origins', $input)) {
            $origins = trim((string) ($input['cors_allowed_origins'] ?? $input['cors.allowed_origins'] ?? '*'));
            $next['cors.allowed_origins'] = $origins !== '' ? $origins : '*';
        }

        if (array_key_exists('rate_limit_enabled', $input) || array_key_exists('rate_limit.enabled', $input)) {
            $next['rate_limit.enabled'] = filter_var($input['rate_limit_enabled'] ?? $input['rate_limit.enabled'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('rate_limit_max_attempts', $input) || array_key_exists('rate_limit.max_attempts', $input)) {
            $next['rate_limit.max_attempts'] = max(1, min(100000, (int) ($input['rate_limit_max_attempts'] ?? $input['rate_limit.max_attempts'])));
        }

        if (array_key_exists('rate_limit_decay_seconds', $input) || array_key_exists('rate_limit.decay_seconds', $input)) {
            $next['rate_limit.decay_seconds'] = max(1, min(86400, (int) ($input['rate_limit_decay_seconds'] ?? $input['rate_limit.decay_seconds'])));
        }

        ClaudeMirrorSetting::setJson(self::SETTINGS_KEY, $next);
        $this->ensureApplied(true);

        return $next;
    }

    public function resetOverrides(): void
    {
        try {
            ClaudeMirrorSetting::where('key', self::SETTINGS_KEY)->delete();
        } catch (\Throwable) {
        }

        $this->ensureApplied(true);
    }

    /**
     * Sanitized runtime configuration snapshot (never exposes Redis passwords).
     *
     * @return array<string, mixed>
     */
    public function publicState(): array
    {
        $this->ensureApplied();
        $overrides = $this->readOverridesFromDatabase();
        $forceHttps = config('claude-mirror.server.force_https');

        return [
            'overrides_active' => count($overrides),
            'override_keys' => array_values(array_keys($overrides)),
            'transport' => [
                'driver' => (string) config('claude-mirror.transport.driver', 'guzzle'),
                'sidecar_url' => (string) config('claude-mirror.transport.sidecar_url', 'http://127.0.0.1:8789'),
                'impersonate' => (string) config('claude-mirror.transport.impersonate', 'chrome'),
            ],
            'artifacts' => [
                'mode' => (string) config('claude-mirror.artifacts.mode', 'subpath'),
                'usercontent_domain' => (string) config('claude-mirror.artifacts.usercontent_domain', ''),
                'frame_domain' => (string) config('claude-mirror.artifacts.frame_domain', ''),
            ],
            'allowed_hosts' => (array) config('claude-mirror.allowed_hosts', []),
            'browser' => [
                'block_telemetry' => (bool) config('claude-mirror.browser.block_telemetry', true),
            ],
            'redis' => [
                'enabled' => (string) config('claude-mirror.redis.enabled', 'auto'),
                'client' => (string) config('claude-mirror.redis.client', 'auto'),
                'resolved_client' => $this->resolveRedisClientDriver(),
                'host' => (string) (config('claude-mirror.redis.host') ?? ''),
                'port' => (int) config('claude-mirror.redis.port', 6379),
                'database' => (int) config('claude-mirror.redis.database', 0),
                'url' => $this->redactRedisUrl((string) (config('claude-mirror.redis.url') ?? '')),
                'has_password' => !empty(config('claude-mirror.redis.password')),
                'persistent' => (bool) config('claude-mirror.redis.persistent', true),
            ],
            'cache' => [
                'store' => (string) (config('claude-mirror.cache.store') ?? ''),
                'models_ttl' => (int) config('claude-mirror.cache.models_ttl', 120),
                'assets_in_redis' => (bool) config('claude-mirror.cache.assets_in_redis', true),
            ],
            'server' => [
                'platform' => (string) config('claude-mirror.server.platform', 'auto'),
                'trust_proxies' => (bool) config('claude-mirror.server.trust_proxies', true),
                'trusted_proxies' => (string) config('claude-mirror.server.trusted_proxies', '*'),
                'force_https' => $forceHttps === null ? 'auto' : ($forceHttps ? 'true' : 'false'),
                'stream_max_execution_time' => (int) config('claude-mirror.server.stream_max_execution_time', 300),
                'disable_output_compression' => (bool) config('claude-mirror.server.disable_output_compression', true),
            ],
            'pool' => [
                'strategy' => (string) config('claude-mirror.pool.strategy', 'least_busy'),
                'max_concurrent_per_token' => (int) config('claude-mirror.pool.max_concurrent_per_token', 5),
                'cooldown_seconds' => (int) config('claude-mirror.pool.cooldown_seconds', 60),
            ],
            'http' => [
                'proxy' => (string) (config('claude-mirror.http.proxy') ?? ''),
                'timeout' => (int) config('claude-mirror.http.timeout', 120),
                'read_timeout' => (int) config('claude-mirror.http.read_timeout', 180),
            ],
            'cors' => [
                'enabled' => (bool) config('claude-mirror.cors.enabled', true),
                'allowed_origins' => (string) config('claude-mirror.cors.allowed_origins', '*'),
            ],
            'rate_limit' => [
                'enabled' => (bool) config('claude-mirror.rate_limit.enabled', false),
                'max_attempts' => (int) config('claude-mirror.rate_limit.max_attempts', 180),
                'decay_seconds' => (int) config('claude-mirror.rate_limit.decay_seconds', 60),
            ],
        ];
    }

    protected function resolveRedisClientDriver(): string
    {
        $configured = strtolower(trim((string) config('claude-mirror.redis.client', 'auto')));
        if (in_array($configured, ['phpredis', 'predis'], true)) {
            return $configured;
        }

        if (extension_loaded('redis')) {
            return 'phpredis';
        }
        if (class_exists(\Predis\Client::class)) {
            return 'predis';
        }

        return 'phpredis';
    }

    protected function normalizeTriState(mixed $raw): string
    {
        if (is_bool($raw)) {
            return $raw ? 'enabled' : 'disabled';
        }

        return match (strtolower(trim((string) $raw))) {
            '1', 'true', 'yes', 'on', 'enabled', 'enable' => 'enabled',
            '0', 'false', 'no', 'off', 'disabled', 'disable' => 'disabled',
            default => 'auto',
        };
    }

    protected function redactRedisUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }

        return preg_replace('#^(redis(?:s)?://[^:]*:)([^@]+)(@)#i', '$1[REDACTED]$3', $url) ?? $url;
    }

    protected function configureRedisStore(): void
    {
        $enabled = $this->normalizeTriState(config('claude-mirror.redis.enabled', 'auto'));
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

        $client = $this->resolveRedisClientDriver();
        $persistent = (bool) config('claude-mirror.redis.persistent', true);

        config([
            'database.redis.client' => $client,
            'database.redis.claude_mirror' => [
                'client' => $client,
                'url' => $url,
                'host' => $host ?: '127.0.0.1',
                'password' => config('claude-mirror.redis.password'),
                'port' => (int) config('claude-mirror.redis.port', 6379),
                'database' => (int) config('claude-mirror.redis.database', 0),
                'persistent' => $persistent,
            ],
            'cache.stores.claude_mirror_redis' => [
                'driver' => 'redis',
                'connection' => 'claude_mirror',
                'lock_connection' => 'claude_mirror',
            ],
        ]);
    }
}
