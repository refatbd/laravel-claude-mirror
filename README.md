# Laravel Claude Mirror

A Laravel Composer package providing a transparent **`claude.ai` Web UI Reverse Proxy**, **Artifacts (`claudeusercontent.com`) multi-origin rewriter**, **encrypted `sessionKey` pooling with `org_id` affinity**, **pluggable HTTP/TLS transport (`guzzle` + optional Python `curl_cffi` sidecar)**, a **Light-Mode Control Panel (`/claude-mirror/admin`)**, and **`UniGPT`-compatible `ClaudeMirror` SaaS hooks**.

---

## Features

- **100% Native `claude.ai` UI Fidelity:** Serves `/`, `/new`, `/chat/{id}`, `/project/{id}`, `/artifacts`, `/recents`, `/settings`, `/_next/*`, `/api/*`, and `/edge-api/*` cleanly with zero floating overlays when run standalone.
- **Unbuffered SSE Streaming:** Streams `/api/organizations/{org_id}/chat_conversations/{id}/completion` responses live while feeding `ClaudeStreamObserver` for telemetry.
- **Dual-Mode Artifacts Support:**
  - `subpath` *(default)*: Rewrites `www.claudeusercontent.com` and `*.frame.claudeusercontent.com` to `/__claude_usercontent/*` and `/__claude_frame/{frameId}/*` so single-domain and `127.0.0.1` setups work without wildcard DNS/SSL.
  - `subdomain`: Maps dedicated `CLAUDE_MIRROR_USERCONTENT_DOMAIN` and `*.CLAUDE_MIRROR_FRAME_DOMAIN` hosts for cross-origin browser sandboxing in production.
- **Pluggable Transport (`guzzle` | `sidecar`):** Use direct Guzzle (with optional HTTP/SOCKS5/WARP proxy) or switch to `sidecar/claude_tls_relay.py` (`curl_cffi` Chrome TLS impersonation) if Cloudflare challenges raw PHP `ext-curl`.
- **SaaS Integration Hooks (`ClaudeMirror`):** Mirrors `Refatbd\LaravelChatGptMirror\Mirror` hooks (`shouldProxyRequestUsing`, `resolveWebContextUsing` with `base_path` & remote delegation, `customizeBrowserSessionUsing`, `interceptBackendRequestUsing`, `observeBackendStreamUsing`, `filterBackendResponseUsing`, `injectBrowserHtmlUsing`, `filterBrowserResponseHeadersUsing`, `authorizeAdminUsing`).

---

## Local Setup & Installation (Path Repository)

In your host Laravel app `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../laravel-claude-mirror",
            "options": { "symlink": true }
        }
    ],
    "require": {
        "refatbd/laravel-claude-mirror": "@dev"
    }
}
```

Then run:

```sh
composer update refatbd/laravel-claude-mirror
php artisan migrate
php artisan claude-mirror:health
```

Open `/claude-mirror/admin` to paste your `sessionKey` (`sk-ant-sid01-...`, HTTP `Cookie:` string, or browser Cookie JSON export), optionally configure `cf_clearance` / proxy / `sidecar`, and verify `/api/organizations`.

---

## Optional `curl_cffi` TLS Sidecar

If Cloudflare returns `403` to direct PHP Guzzle calls:

```sh
python -m venv .venv
.venv/bin/pip install -r sidecar/requirements.txt
python sidecar/claude_tls_relay.py
```

Set `CLAUDE_MIRROR_TRANSPORT=sidecar` in `.env` (or switch it in `/claude-mirror/admin`).

---

## UniGPT / SaaS Hook Integration

Disable standalone root proxy routes or customize prefixes via `.env` (`CLAUDE_MIRROR_WEB_PROXY_ENABLED=false` or `ClaudeMirror::ignoreRoutes()`), then register hooks in your host `ServiceProvider`:

```php
use Refatbd\LaravelClaudeMirror\ClaudeMirror;

ClaudeMirror::authorizeAdminUsing(fn ($request) => (bool) $request->user()?->is_admin);
ClaudeMirror::shouldProxyRequestUsing(fn ($request) => /* host/subpath guard */ true);
ClaudeMirror::resolveWebContextUsing(fn ($request) => [
    'token' => $serverToken,
    'base_path' => '/w/claude',
    'session_user' => ['email' => $user->email],
    'release' => fn (bool $ok) => /* release lease */,
]);
ClaudeMirror::interceptBackendRequestUsing(fn ($request, $path, $ctx) => /* quota preflight */ null);
ClaudeMirror::observeBackendStreamUsing(fn ($event, $telemetry, $request, $path, $ctx) => /* meter usage */ null);
ClaudeMirror::injectBrowserHtmlUsing(fn ($html, $request, $ctx) => /* Shadow-DOM widget */ $html);
```
