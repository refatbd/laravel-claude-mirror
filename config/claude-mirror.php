<?php

declare(strict_types=1);

return [

    'enabled' => env('CLAUDE_MIRROR_ENABLED', true),

    'features' => [
        'web_proxy' => env('CLAUDE_MIRROR_WEB_PROXY_ENABLED', true),
        'api_proxy' => env('CLAUDE_MIRROR_API_PROXY_ENABLED', true),
        'admin' => env('CLAUDE_MIRROR_ADMIN_ENABLED', true),
        'health' => env('CLAUDE_MIRROR_HEALTH_ENABLED', true),
    ],

    'upstream' => env('CLAUDE_MIRROR_UPSTREAM', 'https://claude.ai'),

    'usercontent_upstream' => env('CLAUDE_MIRROR_USERCONTENT_UPSTREAM', 'https://www.claudeusercontent.com'),

    'artifacts' => [
        'mode' => env('CLAUDE_MIRROR_ARTIFACTS_MODE', 'subpath'), // subpath | subdomain
        'usercontent_domain' => env('CLAUDE_MIRROR_USERCONTENT_DOMAIN', ''),
        'frame_domain' => env('CLAUDE_MIRROR_FRAME_DOMAIN', ''),
        'usercontent_prefix' => env('CLAUDE_MIRROR_USERCONTENT_PREFIX', '__claude_usercontent'),
        'frame_prefix' => env('CLAUDE_MIRROR_FRAME_PREFIX', '__claude_frame'),
    ],

    'transport' => [
        'driver' => env('CLAUDE_MIRROR_TRANSPORT', 'guzzle'), // guzzle | sidecar
        'sidecar_url' => env('CLAUDE_MIRROR_SIDECAR_URL', 'http://127.0.0.1:8789'),
        'impersonate' => env('CLAUDE_MIRROR_IMPERSONATE', 'chrome'),
    ],

    'http' => [
        'proxy' => env('CLAUDE_MIRROR_HTTP_PROXY', null),
        'timeout' => (int) env('CLAUDE_MIRROR_REQUEST_TIMEOUT', 120),
        'read_timeout' => (int) env('CLAUDE_MIRROR_READ_TIMEOUT', 180),
        'connect_timeout' => (int) env('CLAUDE_MIRROR_CONNECT_TIMEOUT', 15),
        'verify_ssl' => env('CLAUDE_MIRROR_VERIFY_SSL', true),
        'user_agent' => env(
            'CLAUDE_MIRROR_USER_AGENT',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36'
        ),
    ],

    'pool' => [
        'strategy' => env('CLAUDE_MIRROR_POOL_STRATEGY', 'least_busy'), // least_busy | round_robin
        'enforce_token_concurrency' => env('CLAUDE_MIRROR_ENFORCE_CONCURRENCY', true),
        'max_concurrent_per_token' => (int) env('CLAUDE_MIRROR_MAX_CONCURRENT_PER_TOKEN', 5),
        'cooldown_seconds' => (int) env('CLAUDE_MIRROR_COOLDOWN_SECONDS', 60),
        'static_session_keys' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CLAUDE_MIRROR_SESSION_KEYS', ''))
        ))),
    ],

    'admin' => [
        'key' => env('CLAUDE_MIRROR_ADMIN_KEY', ''),
        'allow_unauthenticated' => env('CLAUDE_MIRROR_ADMIN_ALLOW_UNAUTHENTICATED', false),
    ],

    'allowed_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CLAUDE_MIRROR_ALLOWED_HOSTS', ''))
    ))),

    'browser' => [
        'block_telemetry' => filter_var(env('CLAUDE_MIRROR_BLOCK_TELEMETRY', true), FILTER_VALIDATE_BOOL),
        'noop_telemetry_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CLAUDE_MIRROR_NOOP_HOSTS', 'a-api.anthropic.com,statsig.anthropic.com,rum.browser-intake-datadoghq.com'))
        ))),
        'noop_telemetry_paths' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CLAUDE_MIRROR_NOOP_PATHS', '/api/v2/rum,/api/mojito/v1,/api/event_logging/'))
        ))),
        'proxy_cdn_assets' => env('CLAUDE_MIRROR_PROXY_CDN_ASSETS', false),
    ],

    'routes' => [
        'domain' => env('CLAUDE_MIRROR_DOMAIN', ''),
        'browser_prefix' => env('CLAUDE_MIRROR_BROWSER_PREFIX', ''),
        'api_prefix' => env('CLAUDE_MIRROR_API_PREFIX', 'api'),
        'edge_api_prefix' => env('CLAUDE_MIRROR_EDGE_API_PREFIX', 'edge-api'),
        'next_prefix' => env('CLAUDE_MIRROR_NEXT_PREFIX', '_next'),
        'assets_prefix' => env('CLAUDE_MIRROR_ASSETS_PREFIX', 'assets'),
        'admin_prefix' => env('CLAUDE_MIRROR_ADMIN_PREFIX', 'claude-mirror/admin'),
        'health_path' => env('CLAUDE_MIRROR_HEALTH_PATH', 'claude-mirror/health'),
        'web_middleware' => [],
        'api_middleware' => [],
        'admin_middleware' => [],
    ],

    'storage' => [
        'tokens_table' => env('CLAUDE_MIRROR_TOKENS_TABLE', 'claude_mirror_tokens'),
        'settings_table' => env('CLAUDE_MIRROR_SETTINGS_TABLE', 'claude_mirror_settings'),
    ],

    'redis' => [
        'enabled' => env('CLAUDE_MIRROR_REDIS_ENABLED', 'auto'), // auto | enabled | disabled
        'client' => env('CLAUDE_MIRROR_REDIS_CLIENT', 'auto'), // auto | phpredis | predis
        'url' => env('CLAUDE_MIRROR_REDIS_URL', null),
        'host' => env('CLAUDE_MIRROR_REDIS_HOST', null),
        'port' => (int) env('CLAUDE_MIRROR_REDIS_PORT', 6379),
        'password' => env('CLAUDE_MIRROR_REDIS_PASSWORD', null),
        'database' => (int) env('CLAUDE_MIRROR_REDIS_DB', 0),
    ],

    'cache' => [
        'store' => env('CLAUDE_MIRROR_CACHE_STORE', null),
        'prefix' => env('CLAUDE_MIRROR_CACHE_PREFIX', 'claude_mirror:'),
        'assets_in_redis' => env('CLAUDE_MIRROR_CACHE_ASSETS_IN_REDIS', true),
        'static_assets' => env('CLAUDE_MIRROR_CACHE_STATIC_ASSETS', true),
        'static_ttl_seconds' => (int) env('CLAUDE_MIRROR_STATIC_TTL_SECONDS', 21600),
    ],
];
