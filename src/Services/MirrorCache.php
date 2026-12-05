<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Redis-aware cache, atomic counter, and distributed lock manager with automatic fallback
 * to Laravel's default cache driver when Redis is unavailable or disabled.
 */
class MirrorCache
{
    public function isRedisDesired(): bool
    {
        $raw = config('claude-mirror.redis.enabled', 'auto');
        if (is_bool($raw)) {
            $mode = $raw ? 'enabled' : 'disabled';
        } else {
            $val = strtolower(trim((string) $raw));
            $mode = match ($val) {
                '1', 'true', 'yes', 'on', 'enabled', 'enable' => 'enabled',
                '0', 'false', 'no', 'off', 'disabled', 'disable' => 'disabled',
                default => 'auto',
            };
        }

        if ($mode === 'disabled') {
            return false;
        }

        if ($mode === 'enabled') {
            return true;
        }

        $explicitStore = is_string(config('claude-mirror.cache.store')) ? trim((string) config('claude-mirror.cache.store')) : '';
        if ($explicitStore === 'claude_mirror_redis' || $explicitStore === 'redis') {
            return true;
        }

        return !empty(config('claude-mirror.redis.host')) || !empty(config('claude-mirror.redis.url'));
    }

    public function configuredStoreName(): string
    {
        $configured = config('claude-mirror.cache.store');
        $configuredStr = is_string($configured) ? trim($configured) : '';

        if (!$this->isRedisDesired() && ($configuredStr === 'claude_mirror_redis' || $configuredStr === 'redis')) {
            return (string) config('cache.default', 'array');
        }

        if ($configuredStr !== '') {
            return $configuredStr;
        }

        if ($this->isRedisDesired()) {
            return 'claude_mirror_redis';
        }

        return (string) config('cache.default', 'array');
    }

    public function prefix(): string
    {
        $prefix = (string) config('claude-mirror.cache.prefix', 'claude_mirror:');
        return str_ends_with($prefix, ':') ? $prefix : ($prefix . ':');
    }

    public function key(string $suffix): string
    {
        return $this->prefix() . ltrim($suffix, ':');
    }

    public function store(): Repository
    {
        $preferred = $this->configuredStoreName();

        try {
            return Cache::store($preferred);
        } catch (\Throwable) {
            return Cache::store();
        }
    }

    public function driverName(): string
    {
        try {
            $store = $this->store()->getStore();
            return strtolower(class_basename($store));
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    public function isRedisActive(): bool
    {
        return str_contains($this->driverName(), 'redis');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $fullKey = $this->key($key);
        try {
            return $this->store()->get($fullKey, $default);
        } catch (\Throwable) {
            return $this->fallbackStoreCall(fn (Repository $s) => $s->get($fullKey, $default), $default);
        }
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 300): bool
    {
        $fullKey = $this->key($key);
        $ttl = max(1, $ttlSeconds);
        try {
            return $this->store()->put($fullKey, $value, $ttl);
        } catch (\Throwable) {
            return (bool) $this->fallbackStoreCall(fn (Repository $s) => $s->put($fullKey, $value, $ttl), false);
        }
    }

    public function remember(string $key, int $ttlSeconds, callable $resolver): mixed
    {
        $cached = $this->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $value = $resolver();
        if ($value !== null) {
            $this->put($key, $value, $ttlSeconds);
        }

        return $value;
    }

    public function forget(string $key): bool
    {
        $fullKey = $this->key($key);
        try {
            return $this->store()->forget($fullKey);
        } catch (\Throwable) {
            return (bool) $this->fallbackStoreCall(fn (Repository $s) => $s->forget($fullKey), false);
        }
    }

    /**
     * Atomically increment a numeric counter in Redis / active cache store.
     */
    public function increment(string $key, int $by = 1, int $defaultTtlSeconds = 3600): int
    {
        $fullKey = $this->key($key);
        try {
            $store = $this->store();
            $val = $store->increment($fullKey, $by);
            if (is_int($val)) {
                return $val;
            }
        } catch (\Throwable) {
        }

        $current = (int) $this->get($key, 0);
        $next = $current + $by;
        $this->put($key, $next, $defaultTtlSeconds);
        return $next;
    }

    public function distributedLockSupported(): bool
    {
        try {
            return $this->store()->getStore() instanceof LockProvider;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Acquire a distributed lock if supported, otherwise run callback inline safely.
     */
    public function lock(string $name, int $seconds, callable $callback): mixed
    {
        $lockKey = $this->key('lock:' . $name);
        try {
            $raw = $this->store()->getStore();
            if ($raw instanceof LockProvider) {
                $lock = $raw->lock($lockKey, max(1, $seconds));
                return $lock->block(5, $callback);
            }
        } catch (\Throwable) {
        }

        return $callback();
    }

    /**
     * Test explicit or configured Redis server reachability cleanly without throwing.
     *
     * @param array<string, mixed>|null $overrideParams
     * @return array{ok: bool, client: string, latency_ms: float, ping: ?string, error: ?string}
     */
    public function testRedisConnection(?array $overrideParams = null): array
    {
        $started = microtime(true);
        $hasPhpredis = extension_loaded('redis');
        $hasPredis = class_exists(\Predis\Client::class);

        $clientPref = strtolower(trim((string) ($overrideParams['client'] ?? config('claude-mirror.redis.client', 'auto'))));
        $resolvedClient = match ($clientPref) {
            'predis' => 'predis',
            'phpredis' => 'phpredis',
            default => $hasPhpredis ? 'phpredis' : ($hasPredis ? 'predis' : 'phpredis'),
        };

        if (!$hasPhpredis && !$hasPredis) {
            return [
                'ok' => false,
                'client' => $resolvedClient,
                'latency_ms' => round((microtime(true) - $started) * 1000, 2),
                'ping' => null,
                'error' => 'Neither PHP ext-redis (phpredis) nor predis/predis is installed on this PHP runtime.',
            ];
        }

        $host = trim((string) ($overrideParams['host'] ?? config('claude-mirror.redis.host') ?: '127.0.0.1'));
        $port = max(1, min(65535, (int) ($overrideParams['port'] ?? config('claude-mirror.redis.port', 6379))));
        $database = max(0, min(15, (int) ($overrideParams['database'] ?? config('claude-mirror.redis.database', 0))));
        $password = $overrideParams['password'] ?? config('claude-mirror.redis.password');
        $url = trim((string) ($overrideParams['url'] ?? config('claude-mirror.redis.url') ?? ''));

        try {
            if ($resolvedClient === 'phpredis' && $hasPhpredis && class_exists(\Redis::class)) {
                $redis = new \Redis();
                if ($url !== '' && preg_match('#^redis(?:s)?://#i', $url) === 1) {
                    $parts = parse_url($url);
                    $h = (string) ($parts['host'] ?? $host);
                    $p = (int) ($parts['port'] ?? $port);
                    $redis->connect($h, $p, 2.0);
                    $authPw = isset($parts['pass']) ? (string) $parts['pass'] : (is_string($password) ? $password : '');
                    if ($authPw !== '') {
                        $redis->auth($authPw);
                    }
                } else {
                    $redis->connect($host, $port, 2.0);
                    if (is_string($password) && $password !== '') {
                        $redis->auth($password);
                    }
                }
                if ($database > 0) {
                    $redis->select($database);
                }
                $pong = $redis->ping();
                $pingStr = $pong === true ? 'PONG' : (string) $pong;
                return [
                    'ok' => str_contains(strtoupper($pingStr), 'PONG') || $pong === true,
                    'client' => 'phpredis',
                    'latency_ms' => round((microtime(true) - $started) * 1000, 2),
                    'ping' => $pingStr,
                    'error' => null,
                ];
            }

            if ($hasPredis && class_exists(\Predis\Client::class)) {
                $params = $url !== '' ? $url : [
                    'scheme' => 'tcp',
                    'host' => $host,
                    'port' => $port,
                    'database' => $database,
                    'timeout' => 2.0,
                ];
                if (is_array($params) && is_string($password) && $password !== '') {
                    $params['password'] = $password;
                }
                $predis = new \Predis\Client($params);
                $pong = (string) $predis->ping();
                return [
                    'ok' => str_contains(strtoupper($pong), 'PONG') || $pong === '1',
                    'client' => 'predis',
                    'latency_ms' => round((microtime(true) - $started) * 1000, 2),
                    'ping' => $pong,
                    'error' => null,
                ];
            }
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'client' => $resolvedClient,
                'latency_ms' => round((microtime(true) - $started) * 1000, 2),
                'ping' => null,
                'error' => ClaudeUrlRewriter::scrubSecretTokens($e->getMessage()),
            ];
        }

        return [
            'ok' => false,
            'client' => $resolvedClient,
            'latency_ms' => round((microtime(true) - $started) * 1000, 2),
            'ping' => null,
            'error' => "Requested Redis client '{$resolvedClient}' is not available on this PHP runtime.",
        ];
    }

    /**
     * Full cache/Redis health diagnostics without throwing when Redis is offline.
     *
     * @return array<string, mixed>
     */
    public function diagnostics(): array
    {
        $configuredStore = $this->configuredStoreName();
        $desired = $this->isRedisDesired();
        $mode = strtolower(trim((string) config('claude-mirror.redis.enabled', 'auto')));
        $configuredClient = strtolower(trim((string) config('claude-mirror.redis.client', 'auto')));
        $driver = $this->driverName();
        $redisActive = str_contains($driver, 'redis');
        $fallbackActive = $desired && !$redisActive;

        $pingResult = null;
        $error = null;
        $redisReachable = false;
        $started = microtime(true);

        if ($desired || !empty(config('claude-mirror.redis.host')) || !empty(config('claude-mirror.redis.url'))) {
            try {
                if ($redisActive) {
                    $connName = (string) config('cache.stores.' . $configuredStore . '.connection', 'claude_mirror');
                    $pong = Redis::connection($connName)->ping();
                    $pingResult = is_bool($pong) ? ($pong ? 'PONG' : 'ERR') : (string) $pong;
                    $redisReachable = true;
                } else {
                    $probe = $this->testRedisConnection();
                    $pingResult = $probe['ping'];
                    $redisReachable = $probe['ok'];
                    $error = $probe['error'];
                }
            } catch (\Throwable $e) {
                $error = ClaudeUrlRewriter::scrubSecretTokens($e->getMessage());
            }
        }

        $operational = false;
        try {
            $probeKey = 'health:probe:' . getmypid();
            $this->put($probeKey, 'ok', 10);
            $operational = $this->get($probeKey) === 'ok';
            $this->forget($probeKey);
        } catch (\Throwable $e) {
            $error = $error ?: ClaudeUrlRewriter::scrubSecretTokens($e->getMessage());
        }

        $latencyMs = round((microtime(true) - $started) * 1000, 2);

        return [
            'configured_store' => $configuredStore,
            'driver' => $driver,
            'redis_mode' => $mode !== '' ? $mode : 'auto',
            'redis_client' => $configuredClient !== '' ? $configuredClient : 'auto',
            'redis_desired' => $desired,
            'redis_active' => $redisActive,
            'redis_reachable' => $redisReachable,
            'redis_ping' => $pingResult,
            'cache_operational' => $operational,
            'fallback_active' => $fallbackActive,
            'locks_supported' => $this->distributedLockSupported(),
            'phpredis_loaded' => extension_loaded('redis'),
            'predis_installed' => class_exists(\Predis\Client::class),
            'prefix' => $this->prefix(),
            'latency_ms' => $latencyMs,
            'error' => $error,
        ];
    }

    protected function fallbackStoreCall(callable $fn, mixed $default = null): mixed
    {
        try {
            return $fn(Cache::store());
        } catch (\Throwable) {
            return $default;
        }
    }
}
