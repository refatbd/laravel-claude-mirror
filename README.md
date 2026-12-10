# Laravel Claude Mirror

[![Tests](https://github.com/refatbd/laravel-claude-mirror/actions/workflows/tests.yml/badge.svg)](https://github.com/refatbd/laravel-claude-mirror/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/refatbd/laravel-claude-mirror.svg?style=flat-square)](https://packagist.org/packages/refatbd/laravel-claude-mirror)
[![PHP Version](https://img.shields.io/packagist/php-v/refatbd/laravel-claude-mirror.svg?style=flat-square)](composer.json)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE)

A production-ready Laravel Composer package providing a **Claude.ai Web UI Reverse Proxy**, **Dual Anthropic (`/v1/messages`) & OpenAI-Compatible (`/v1/chat/completions`) API Gateway**, **Artifacts (`claudeusercontent.com`) Multi-Origin Rewriter**, **Multi-Account Encrypted `sessionKey` Pooling**, **SaaS Auth & Telemetry Hooks**, and a **5-Menu Light-Mode Control Suite** — built for **universal web servers (Apache/Webuzo, Nginx, LiteSpeed/OpenLiteSpeed, Caddy, FrankenPHP, Laravel Octane)** and **dynamic Redis (`auto | enabled | disabled`)** with native **Pure PHP `curl_multi` HTTP/2 streaming** plus an optional Chrome TLS `sidecar`.

Developed by [Mostafizur Rahman Refat](https://github.com/refatbd).

---

## Navigation & Built-in Interfaces

| Interface | Default URL | Description |
| :--- | :--- | :--- |
| **Claude Web Proxy** *(Optional)* | `/` | Full-fidelity `claude.ai` reverse proxy (`/`, `/new`, `/chat/{id}`, `/project/{id}`, `/artifacts`, `/recents`, `/settings`, `/_next/*`, `/api/*`, `/edge-api/*`) with zero floating overlays. Disable via `CLAUDE_MIRROR_WEB_PROXY_ENABLED=false` for API-only SaaS apps. |
| **Settings & Admin Dashboard** | `/claude-mirror/admin` | **Clean Light-Mode Control Panel.** Upload or paste `calude.txt`, Cookie-Editor JSON, Netscape cookies, or DevTools `cURL`; edit per-account `User-Agent` (with 1-click browser UA matching), `cf_clearance`, and proxy overrides inline; configure Redis, Web Server, CORS, Pool, and Rate Limiting live in DB. |
| **Interactive Playground** | `/claude-mirror/playground` | Protected browser UI (`AuthorizeAdmin`) to test both `POST /v1/messages` (Anthropic) and `POST /v1/chat/completions` (OpenAI-compatible adapter) live with SSE streaming, attachment uploads, and conversation continuation. |
| **Swagger UI API Docs** | `/claude-mirror/api-docs` | Local offline OpenAPI `3.1.0` documentation rendered from `/claude-mirror/openapi` (`?format=json` or `?format=yaml`). |
| **Help & About Reference** | `/claude-mirror/help` | Searchable 13-section interactive reference with sticky TOC (`IntersectionObserver`), beginner `Cookie-Editor` walkthrough, HTTP/2 vs Sidecar guide, dynamic `.env` map, SaaS hooks, server recipes, and troubleshooting. |
| **Dual `/v1` API Gateway** | `/v1/*` | Drop-in `/v1/models`, `/v1/messages` (Anthropic native), `/v1/chat/completions` (OpenAI-compatible JSON adapter backed strictly by your connected Claude accounts), and `/v1/capabilities`. |
| **Control & Diagnostics APIs** | `/claude-mirror/api/*`, `/claude-mirror/health`, `/claude-mirror/diagnostics` | Conversation listing/search/export/delete, binary uploads (`/claude-mirror/api/files`), runtime settings API, and liveness/diagnostics JSON. |

---

## Key Capabilities

* **Dual `/v1` API Compatibility (`Anthropic` + `OpenAI` Adapter):** Works natively with Anthropic SDKs (`/v1/messages`, `x-api-key`) and OpenAI SDKs/tools like Cursor, Continue, n8n, or Open WebUI (`/v1/chat/completions`, `Authorization: Bearer ...`). Every request is fulfilled exclusively by your pooled `claude.ai` accounts and Claude models.
* **Zero-Python Pure PHP HTTP/2 Streaming (`guzzle` Driver):** `GuzzleTransport` streams SSE via native PHP `curl_multi` with `CURL_HTTP_VERSION_2TLS` so streaming completion calls keep HTTP/2 ALPN TLS instead of falling back to HTTP/1.1 `StreamHandler`, captures Cloudflare edge continuity cookies (`__cf_bm`, `_cfuvid`, `__cfruid`), and automatically self-heals expired `cf_clearance` cookies once if direct retry succeeds.
* **Optional Chrome TLS Sidecar (`sidecar` Driver):** Switch cleanly to `sidecar/claude_tls_relay.py` (`curl_cffi`) in `.env` or `/claude-mirror/admin` when deploying behind strict datacenter IPs that reject PHP `ext-curl` TLS fingerprints.
* **Smart Token Extraction & Per-Account Editing:** Drag/drop or `Ctrl+V` paste `calude.txt` / Cookie JSON (with UTF-8 BOM support), `cURL`, Netscape cookies, or raw `sk-ant-sid...` tokens, or click **Edit** next to any stored account to manage `User-Agent`, `cf_clearance`, and per-account proxies without re-entering `sessionKey`.
* **Fail-Closed Production Security:** `/claude-mirror/admin`, `/claude-mirror/playground`, `/claude-mirror/diagnostics`, and `claude_mirror_control` cookies fail closed when `APP_ENV=production` unless `CLAUDE_MIRROR_ADMIN_KEY` or `ClaudeMirror::authorizeAdminUsing()` authorizes access; `/v1/*` and `/claude-mirror/api/*` fail closed with `401` in production unless `CLAUDE_MIRROR_API_KEY` or `ClaudeMirror::authenticateApiKeyUsing()` is configured.
* **Dual-Mode Artifacts Origin Rewriting:** Supports `subpath` (`/__claude_usercontent/*`, `/__claude_frame/{frameId}/*`) for localhost and single-domain setups, and `subdomain` (`CLAUDE_MIRROR_USERCONTENT_DOMAIN`, `CLAUDE_MIRROR_FRAME_DOMAIN`) for cross-origin production isolation.

---

## Installation

Install the package via Composer:

```bash
composer require refatbd/laravel-claude-mirror
```

Run the installer to publish configuration, run migrations, generate `CLAUDE_MIRROR_API_KEY` in `.env`, and optionally write server rules:

```bash
php artisan claude-mirror:install
# Or target Apache / Webuzo directly:
php artisan claude-mirror:install --server=webuzo
```

Optional publish tags:

```bash
php artisan vendor:publish --tag=claude-mirror-config
php artisan vendor:publish --tag=claude-mirror-migrations
php artisan vendor:publish --tag=claude-mirror-deploy
```

---

## Building a SaaS with This Package

`laravel-claude-mirror` mirrors the static hook ergonomics of `Refatbd\LaravelChatGptMirror\Mirror` so it drops cleanly into multi-tenant Laravel SaaS applications without hijacking your landing page or customer auth routes.

### 1. Keep Your Host SaaS Routes Isolated (`.env`)

```env
CLAUDE_MIRROR_WEB_PROXY_ENABLED=false
CLAUDE_MIRROR_ROOT_ALIASES=false

CLAUDE_MIRROR_API_KEY=sk-claude-mirror-your-secret-key
CLAUDE_MIRROR_ADMIN_KEY=your-strong-admin-secret
CLAUDE_MIRROR_ALLOWED_HOSTS=api.yoursaas.com

# Optional custom mount prefixes or subdomain
# CLAUDE_MIRROR_DOMAIN=claude.yoursaas.com
CLAUDE_MIRROR_OPENAI_PREFIX=v1
CLAUDE_MIRROR_ADMIN_PREFIX=internal/claude-admin
CLAUDE_MIRROR_PLAYGROUND_PREFIX=internal/claude-playground
CLAUDE_MIRROR_HELP_PREFIX=internal/claude-help
```

### 2. Per-Customer SaaS Hooks (`AppServiceProvider::boot()`)

```php
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Facades\ClaudeMirror;

public function boot(): void
{
    // 1. Authenticate per-tenant API keys on /v1/* and /claude-mirror/api/*
    ClaudeMirror::authenticateApiKeyUsing(function (string $token, Request $request) {
        $record = \App\Models\CustomerApiKey::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('active', true)
            ->first();

        return $record ? ['user_id' => $record->user_id, 'plan' => $record->user->plan] : false;
    });

    // 2. Restrict Admin Dashboard, Playground & Diagnostics to SaaS admins
    ClaudeMirror::authorizeAdminUsing(fn (Request $request): bool => (bool) $request->user()?->is_admin);

    // 3. Optional Web UI proxy context & hooks (when hosting shared Claude Web UI)
    ClaudeMirror::shouldProxyRequestUsing(fn (Request $request): bool => true);
    ClaudeMirror::resolveWebContextUsing(fn (Request $request): ?array => null);
    ClaudeMirror::customizeBrowserSessionUsing(fn (array $session, Request $request, $user): array => $session);
    ClaudeMirror::interceptBackendRequestUsing(fn (Request $request, string $path, array $ctx) => null);
    ClaudeMirror::observeBackendStreamUsing(function (string $event, array $telemetry, Request $request, string $path, array $ctx): void {
        // Meter token/message usage
    });
    ClaudeMirror::filterBackendResponseUsing(fn ($response, Request $request, string $path, array $ctx) => $response);
    ClaudeMirror::injectBrowserHtmlUsing(fn (string $html, Request $request, array $ctx): string => $html);
    ClaudeMirror::filterBrowserResponseHeadersUsing(fn (array $headers, Request $request, array $ctx): array => $headers);
}
```

You can also disable package routes or migrations in `AppServiceProvider::register()` using `ClaudeMirror::ignoreRoutes()` and `ClaudeMirror::ignoreMigrations()`, or assign middleware arrays (`routes.web_middleware`, `routes.api_middleware`, `routes.admin_middleware`) and aliases (`claude-mirror.admin`, `claude-mirror.runtime`, `claude-mirror.api_key`, `claude-mirror.control`).

---

## Configuration (`.env`)

```env
CLAUDE_MIRROR_ENABLED=true
CLAUDE_MIRROR_WEB_PROXY_ENABLED=true
CLAUDE_MIRROR_API_PROXY_ENABLED=true
CLAUDE_MIRROR_OPENAI_API_ENABLED=true
CLAUDE_MIRROR_NATIVE_API_ENABLED=true
CLAUDE_MIRROR_ADMIN_ENABLED=true
CLAUDE_MIRROR_PLAYGROUND_ENABLED=true
CLAUDE_MIRROR_HELP_ENABLED=true
CLAUDE_MIRROR_DOCS_ENABLED=true
CLAUDE_MIRROR_HEALTH_ENABLED=true
CLAUDE_MIRROR_ROOT_ALIASES=false

# Auth & Hosts
CLAUDE_MIRROR_API_KEY=sk-claude-mirror-your-secret-key
CLAUDE_MIRROR_ADMIN_KEY=your-strong-admin-key
CLAUDE_MIRROR_ALLOWED_HOSTS=claude.example.com

# Transport (guzzle uses libcurl, php_stream uses the PHP HTTP/1.1 stream wrapper)
CLAUDE_MIRROR_TRANSPORT=guzzle
CLAUDE_MIRROR_SIDECAR_URL=http://127.0.0.1:8789
CLAUDE_MIRROR_HTTP_PROXY=
CLAUDE_MIRROR_VERIFY_SSL=true

# Artifacts Mode (subpath | subdomain)
CLAUDE_MIRROR_ARTIFACTS_MODE=subpath
CLAUDE_MIRROR_USERCONTENT_DOMAIN=
CLAUDE_MIRROR_FRAME_DOMAIN=

# Pool & Timeouts
CLAUDE_MIRROR_POOL_STRATEGY=least_busy
CLAUDE_MIRROR_MAX_CONCURRENT_PER_TOKEN=5
CLAUDE_MIRROR_COOLDOWN_SECONDS=60
CLAUDE_MIRROR_REQUEST_TIMEOUT=120
CLAUDE_MIRROR_READ_TIMEOUT=180

# Universal Server, CORS & Rate Limiting (Live-editable in /claude-mirror/admin)
CLAUDE_MIRROR_SERVER_PLATFORM=auto
CLAUDE_MIRROR_TRUST_PROXIES=true
CLAUDE_MIRROR_TRUSTED_PROXIES=*
CLAUDE_MIRROR_FORCE_HTTPS=
CLAUDE_MIRROR_STREAM_MAX_EXECUTION_TIME=300
CLAUDE_MIRROR_DISABLE_OUTPUT_COMPRESSION=true
CLAUDE_MIRROR_CORS_ENABLED=true
CLAUDE_MIRROR_CORS_ALLOWED_ORIGINS=*
CLAUDE_MIRROR_RATE_LIMIT_ENABLED=false
CLAUDE_MIRROR_RATE_LIMIT_MAX_ATTEMPTS=180
CLAUDE_MIRROR_RATE_LIMIT_DECAY_SECONDS=60

# Optional Dynamic Redis (auto | enabled | disabled)
CLAUDE_MIRROR_REDIS_ENABLED=auto
CLAUDE_MIRROR_REDIS_CLIENT=auto
CLAUDE_MIRROR_REDIS_HOST=127.0.0.1
CLAUDE_MIRROR_REDIS_PORT=6379
CLAUDE_MIRROR_REDIS_PASSWORD=
CLAUDE_MIRROR_REDIS_DB=0
```

---

## Universal Production Deployment & Artisan CLI

### cPanel Apache setup with PHP, without Caddy or Python

Point the cPanel document root at Laravel's `public` directory and set
`APP_URL` to the site's public HTTPS origin. Run the installer in your Laravel
app. It selects the `php_stream` HTTP
transport, applies migrations, and configures Authorization forwarding and SSE
in `public/.htaccess`. It generates an admin key if the app has none. PHP needs
OpenSSL, `allow_url_fopen`, and outbound HTTPS to Claude.ai.

```bash
php artisan claude-mirror:install --shared-hosting --voice --voice-relay=apache --server=apache
```

**Apache without a separate relay service.** The installer saves the PHP
authorization helper, its private settings, and an `apache-voice.conf` include
in `storage/app/claude-mirror/voice-apache/`. Apache launches the PHP CLI helper
through `RewriteMap prg`. The helper authorizes the two voice endpoints through
Laravel, and Apache upgrades and tunnels their WebSockets to Claude.ai using
verified TLS. Chat, dictation and live voice run without Caddy or Python.

The cPanel provider must place the generated include inside the site's public
HTTPS Apache virtual host, before broader proxy rules, and reload Apache. This
requires `mod_rewrite`, `mod_headers`, `mod_ssl`, `mod_proxy`,
`mod_proxy_http` and `mod_proxy_wstunnel`. Normal `.htaccess` access is enough
for chat and attachments. `RewriteMap prg` requires virtual-host access. On
Linux, the authorizer runs as the unprivileged cPanel account. Use
`--apache-account=user:group` if the account and group names differ, and
`--apache-ca-file` if the installer cannot locate the system CA bundle. Have
the provider reload Apache after updating the include or its private settings.
Keep those settings outside the document root.

Open `/claude-mirror/admin`, choose `calude.txt`, and select **Verify & Save
Session**. Confirm an active account, then open `/new` to check chat,
attachment upload, dictation, and Live Voice. Local Apache testing verified a
fresh import, chat and PDF upload, dictation from a virtual microphone, and
WebRTC audio in both directions.

**Caddy relay for other hosts.** Use `--voice-relay=caddy` with `--voice`
if the hosting provider already uses Caddy for the WebSocket relay. Omit
`--voice` for chat and attachments on a PHP-only plan. With the Caddy mode,
the installer generates the relay key and creates a Caddyfile,
relay environment file and virtual-host include in
`storage/app/claude-mirror/voice/`. Files containing the relay key stay outside
the document root. The default relay binds to `127.0.0.1:8788` and authorizes
through the HTTPS origin in `APP_URL`. Use `--voice-port` if the port is in use.

The hosting provider must run the relay and include the generated
`apache-voice.conf` inside the public HTTPS virtual host, ahead of any catch-all
proxy. On Apache this needs WebSocket proxy support. On LiteSpeed the
`ProxyPass` rules also belong in the virtual host configuration. Only the two
Claude voice endpoint prefixes go to the relay. Regular HTTP requests continue
to use Laravel. The provider can run the relay under its existing service supervisor.

```bash
caddy run --config storage/app/claude-mirror/voice/Caddyfile \
  --envfile storage/app/claude-mirror/voice/relay.env --adapter caddyfile
```

For a site already served by Caddy, the local integration also works as a
[site-block import](deployment/claude-voice.caddy). Keep the Laravel authorization
endpoint under the same access middleware as the mirror and set
`persist_config off` in Caddy when its environment contains the relay key.

```bash
# Write .htaccess rules (Authorization header forwarding + unbuffered SSE) for Webuzo/Apache/LiteSpeed
php artisan claude-mirror:server webuzo --write --vhost --domain=claude.example.com --root=/home/user/public_html/public

# Print Nginx, Caddy/FrankenPHP, or Octane configuration
php artisan claude-mirror:server nginx --vhost --domain=claude.example.com --root=/var/www/app/public
php artisan claude-mirror:server caddy --vhost --domain=claude.example.com --root=/var/www/app/public

# Account & Health CLI
php artisan claude-mirror:token-add "sk-ant-sid01-..." --name="Primary Claude"
php artisan claude-mirror:token-list
php artisan claude-mirror:tokens:probe
php artisan claude-mirror:health
```

---

## Optional `curl_cffi` TLS Sidecar

If your cloud VPS IP receives strict TLS fingerprint challenges (`403`) on direct PHP requests and you do not use a residential/WARP proxy:

```bash
python -m venv .venv
.venv/bin/pip install -r sidecar/requirements.txt
python sidecar/claude_tls_relay.py
```

Set `CLAUDE_MIRROR_TRANSPORT=sidecar` in `.env` or switch drivers live from `/claude-mirror/admin`.

---

## Testing & Quality

```bash
composer validate --strict
composer test
# or
vendor/bin/phpunit --testdox
```

---

## Changelog & License

Please see [CHANGELOG](CHANGELOG.md) for recent changes and [License File](LICENSE) for MIT licensing details.
