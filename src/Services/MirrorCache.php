<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Redis-aware cache manager with automatic fallback to Laravel's default cache driver
 * when Redis is unavailable or disabled.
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
        try {
            return Cache::store($this->configuredStoreName());
        } catch (\Throwable) {
            return Cache::store();
        }
    }

    public function isRedisActive(): bool
    {
        try {
            $driver = strtolower(class_basename($this->store()->getStore()));
            return str_contains($driver, 'redis');
        } catch (\Throwable) {
            return false;
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $fullKey = $this->key($key);
        try {
            return $this->store()->get($fullKey, $default);
        } catch (\Throwable) {
            try {
                return Cache::store()->get($fullKey, $default);
            } catch (\Throwable) {
                return $default;
            }
        }
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 300): bool
    {
        $fullKey = $this->key($key);
        $ttl = max(1, $ttlSeconds);
        try {
            return $this->store()->put($fullKey, $value, $ttl);
        } catch (\Throwable) {
            try {
                return Cache::store()->put($fullKey, $value, $ttl);
            } catch (\Throwable) {
                return false;
            }
        }
    }

    public function forget(string $key): bool
    {
        $fullKey = $this->key($key);
        try {
            return $this->store()->forget($fullKey);
        } catch (\Throwable) {
            try {
                return Cache::store()->forget($fullKey);
            } catch (\Throwable) {
                return false;
            }
        }
    }
}
