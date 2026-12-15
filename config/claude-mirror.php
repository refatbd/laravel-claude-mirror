<?php

declare(strict_types=1);

return [

    'enabled' => env('CLAUDE_MIRROR_ENABLED', true),

    'features' => [
        'web_proxy' => env('CLAUDE_MIRROR_WEB_PROXY_ENABLED', true),
        'api_proxy' => env('CLAUDE_MIRROR_API_PROXY_ENABLED', true),
        'openai_api' => env('CLAUDE_MIRROR_OPENAI_API_ENABLED', true),
        'mirror_api' => env('CLAUDE_MIRROR_NATIVE_API_ENABLED', true),
        'admin' => env('CLAUDE_MIRROR_ADMIN_ENABLED', true),
        'playground' => env('CLAUDE_MIRROR_PLAYGROUND_ENABLED', true),
        'help' => env('CLAUDE_MIRROR_HELP_ENABLED', true),
        'docs' => env('CLAUDE_MIRROR_DOCS_ENABLED', true),
        'health' => env('CLAUDE_MIRROR_HEALTH_ENABLED', true),
        'root_aliases' => env('CLAUDE_MIRROR_ROOT_ALIASES', false),
    ],

    'api_key' => env('CLAUDE_MIRROR_API_KEY', ''),

    'api_allow_unauthenticated' => env('CLAUDE_MIRROR_API_ALLOW_UNAUTHENTICATED', false),

    'upstream' => env('CLAUDE_MIRROR_UPSTREAM', 'https://claude.ai'),

    'usercontent_upstream' => env('CLAUDE_MIRROR_USERCONTENT_UPSTREAM', 'https://www.claudeusercontent.com'),

    'voice' => [
        'relay_key' => env('CLAUDE_MIRROR_VOICE_RELAY_KEY', ''),
    ],

    'artifacts' => [
        'mode' => env('CLAUDE_MIRROR_ARTIFACTS_MODE', 'subpath'), // subpath | subdomain
        'usercontent_domain' => env('CLAUDE_MIRROR_USERCONTENT_DOMAIN', ''),
        'frame_domain' => env('CLAUDE_MIRROR_FRAME_DOMAIN', ''),
        'usercontent_prefix' => env('CLAUDE_MIRROR_USERCONTENT_PREFIX', '__claude_usercontent'),
        'frame_prefix' => env('CLAUDE_MIRROR_FRAME_PREFIX', '__claude_frame'),
    ],

    'transport' => [
        'driver' => env('CLAUDE_MIRROR_TRANSPORT', 'guzzle'), // guzzle | php_stream | binary | sidecar
        'sidecar_url' => env('CLAUDE_MIRROR_SIDECAR_URL', 'http://127.0.0.1:8789'),
        'binary_path' => env('CLAUDE_MIRROR_TLS_BINARY', ''),
        'binary_mode' => env('CLAUDE_MIRROR_TLS_BINARY_MODE', 'auto'), // auto | curl_impersonate | utls
        'impersonate' => env('CLAUDE_MIRROR_IMPERSONATE', 'chrome'),
    ],

    'http' => [
        'proxy' => env('CLAUDE_MIRROR_HTTP_PROXY', null),
        'timeout' => (int) env('CLAUDE_MIRROR_REQUEST_TIMEOUT', 120),
        // Idle time allowed between bytes, not the life of the request.
        'read_timeout' => (int) env('CLAUDE_MIRROR_READ_TIMEOUT', 180),
        // The whole life of one streamed reply. 0 removes the cap and leaves
        // read_timeout as the only guard against a connection that has gone
        // quiet. Keep it above the longest answer your users ask for.
        'stream_timeout' => (int) env('CLAUDE_MIRROR_STREAM_TIMEOUT', 3600),
        'connect_timeout' => (int) env('CLAUDE_MIRROR_CONNECT_TIMEOUT', 15),
        'verify_ssl' => env('CLAUDE_MIRROR_VERIFY_SSL', true),
        'user_agent' => env(
            'CLAUDE_MIRROR_USER_AGENT',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36'
        ),
    ],

    'pool' => [
        'strategy' => env('CLAUDE_MIRROR_POOL_STRATEGY', 'least_busy'), // least_busy | round_robin | random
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
        'openai_prefix' => env('CLAUDE_MIRROR_OPENAI_PREFIX', 'v1'),
        'next_prefix' => env('CLAUDE_MIRROR_NEXT_PREFIX', '_next'),
        'assets_prefix' => env('CLAUDE_MIRROR_ASSETS_PREFIX', 'assets'),
        'admin_prefix' => env('CLAUDE_MIRROR_ADMIN_PREFIX', 'claude-mirror/admin'),
        'playground_prefix' => env('CLAUDE_MIRROR_PLAYGROUND_PREFIX', 'claude-mirror/playground'),
        'docs_prefix' => env('CLAUDE_MIRROR_DOCS_PREFIX', 'claude-mirror'),
        'help_prefix' => env('CLAUDE_MIRROR_HELP_PREFIX', 'claude-mirror/help'),
        'mirror_api_prefix' => env('CLAUDE_MIRROR_API_GATEWAY_PREFIX', 'claude-mirror/api'),
        'health_path' => env('CLAUDE_MIRROR_HEALTH_PATH', 'claude-mirror/health'),
        'diagnostics_path' => env('CLAUDE_MIRROR_DIAGNOSTICS_PATH', 'claude-mirror/diagnostics'),
        'web_middleware' => [],
        'api_middleware' => [],
        'admin_middleware' => [],
    ],

    'storage' => [
        'tokens_table' => env('CLAUDE_MIRROR_TOKENS_TABLE', 'claude_mirror_tokens'),
        'conversations_table' => env('CLAUDE_MIRROR_CONVERSATIONS_TABLE', 'claude_mirror_conversations'),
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
        'persistent' => env('CLAUDE_MIRROR_REDIS_PERSISTENT', true),
    ],

    'cache' => [
        'store' => env('CLAUDE_MIRROR_CACHE_STORE', null),
        'prefix' => env('CLAUDE_MIRROR_CACHE_PREFIX', 'claude_mirror:'),
        'models_ttl' => (int) env('CLAUDE_MIRROR_MODELS_CACHE_TTL', 120),
        'settings_ttl' => (int) env('CLAUDE_MIRROR_SETTINGS_CACHE_TTL', 300),
        'assets_in_redis' => env('CLAUDE_MIRROR_CACHE_ASSETS_IN_REDIS', true),
        'static_assets' => env('CLAUDE_MIRROR_CACHE_STATIC_ASSETS', true),
        'static_ttl_seconds' => (int) env('CLAUDE_MIRROR_STATIC_TTL_SECONDS', 21600),
    ],

    'server' => [
        'platform' => env('CLAUDE_MIRROR_SERVER_PLATFORM', 'auto'),
        'trust_proxies' => env('CLAUDE_MIRROR_TRUST_PROXIES', true),
        'trusted_proxies' => env('CLAUDE_MIRROR_TRUSTED_PROXIES', '*'),
        'force_https' => env('CLAUDE_MIRROR_FORCE_HTTPS', null),
        'stream_max_execution_time' => (int) env('CLAUDE_MIRROR_STREAM_MAX_EXECUTION_TIME', 300),
        'disable_output_compression' => env('CLAUDE_MIRROR_DISABLE_OUTPUT_COMPRESSION', true),
    ],

    'cors' => [
        'enabled' => env('CLAUDE_MIRROR_CORS_ENABLED', true),
        'allowed_origins' => env('CLAUDE_MIRROR_CORS_ALLOWED_ORIGINS', '*'),
        'allow_methods' => env('CLAUDE_MIRROR_CORS_ALLOW_METHODS', 'GET, POST, PUT, PATCH, DELETE, OPTIONS'),
        'allow_headers' => env('CLAUDE_MIRROR_CORS_ALLOW_HEADERS', 'Authorization, x-api-key, anthropic-version, Content-Type, X-Requested-With, X-Request-Id, Accept, Origin'),
        'expose_headers' => env('CLAUDE_MIRROR_CORS_EXPOSE_HEADERS', 'X-Request-Id, X-Mirror-Conversation-Id, X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset, Retry-After'),
    ],

    'rate_limit' => [
        'enabled' => env('CLAUDE_MIRROR_RATE_LIMIT_ENABLED', false),
        'max_attempts' => (int) env('CLAUDE_MIRROR_RATE_LIMIT_MAX_ATTEMPTS', 180),
        'decay_seconds' => (int) env('CLAUDE_MIRROR_RATE_LIMIT_DECAY_SECONDS', 60),
    ],

    'saas' => [
        'internal_prefix' => env('CLAUDE_MIRROR_SAAS_INTERNAL_PREFIX', '/_unigpt'),
        'blocked_client_cookies' => [
            'unigpt_proxy_session',
            'unigpt_device_uuid',
        ],
        'pool_status_header' => env('CLAUDE_MIRROR_SAAS_POOL_STATUS_HEADER', 'X-UniGPT-Pool-Status'),
        'pool_busy_code' => env('CLAUDE_MIRROR_SAAS_POOL_BUSY_CODE', 'unigpt_pool_busy'),
        'tab_server_header' => env('CLAUDE_MIRROR_SAAS_TAB_SERVER_HEADER', 'X-UniGPT-Tab-Server'),
    ],
];
