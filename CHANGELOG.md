# Changelog

All notable changes to `refatbd/laravel-claude-mirror` will be documented in this file.

## [2.3.0] - 2026-12-15

### Fixed

- **A streamed reply is no longer cut off part-way through.** `http.read_timeout` was spent as `CURLOPT_TIMEOUT`, which caps the whole transfer rather than the idle time between bytes, so a reply that was simply long was ended mid-sentence at the 180-second default. `read_timeout` now means what its name says: the time a stream may go quiet, enforced in the read loop itself rather than through `CURLOPT_LOW_SPEED_*`, which measures an average and so stays healthy for a long time after a stream dies.
- **A stream that breaks now reports it.** `curl_multi` keeps a transfer's result on the multi handle, and the streaming loop never read it, so a cut connection looked exactly like a finished reply — which is why nothing in any log or counter marked the break. A transfer that ends with an error, or that goes idle past `read_timeout`, now raises `UpstreamRequestException`.
- **PHP's own execution limit is lifted for a streamed reply.** Nothing in this package ever called `set_time_limit`, so a host's default (often 30 or 180 seconds) cut long replies off however generous the transport's timeouts were. The limit is now the stream's own cap plus a minute.
- **A binary stream's outcome is no longer assumed to be success.** `application/connect+proto` carries no events the stream observer can read, and every such stream was recorded as completed — a failed reply released its token slot with status 200, left `consecutive_errors` at zero and wrote nothing to the failure log. The outcome now comes from whether the read threw.

### Added

- `http.stream_timeout` (`CLAUDE_MIRROR_STREAM_TIMEOUT`, default 3600) caps the whole life of one streamed reply, which is what `read_timeout` used to do by accident. Set it to 0 to remove the cap and leave `read_timeout` as the only guard.

## [2.2.5] - 2026-12-14

### Fixed

- `SecurityService::isAllowedHost()` no longer answers `421 Misdirected Request` for the machine's own address. A non-empty `claude-mirror.allowed_hosts` used to be the entire allowlist, so `127.0.0.1`, `localhost` and `::1` were rejected unless listed by hand — breaking local development, and any reverse proxy that forwards `Host: 127.0.0.1` rather than the public name. Loopback and the host from `APP_URL` are now accepted before the list is consulted, matching `refatbd/laravel-chatgpt-mirror`.
- Host headers carrying an IPv6 literal are parsed correctly. Reducing a header with `explode(':', $host, 2)[0]` left `[::1]:8000` and `::1` as an empty string, so every IPv6 request was refused. The same fix applies to the `artifacts.usercontent_domain` and `artifacts.frame_domain` comparisons.

## [2.2.4] - 2026-12-12

### Fixed

- Implemented live `$streamDriver` pipe streaming with `--no-buffer` (`-N`) in `BinaryTlsTransport::sendViaCurlImpersonate()` when `stream: true` is passed, eliminating full-response buffering and timeout-induced `"Can't connect. Retrying"` / `"Claude's replies aren't reaching this page"` errors.
- Enabled real-time streaming in `ClaudeApiProxyController` for Connect-RPC `application/connect+proto` (`/StreamTimeline`) and `/watch` endpoints while preserving binary framing and `Content-Type`.

## [2.2.3] - 2026-12-12

### Fixed

- Forwarded `x-frame-*` headers (`x-frame-cp`, `x-frame-surface`, `x-frame-platform`, `x-frame-client-version`, `x-frame-session-id`, etc.) in `ResolvesClaudeProxyContext::buildUpstreamHeaders()` so `/api/frame/*` (Your library / Artifacts / Folders) endpoints route properly upstream and return `200 OK` instead of `404`.

## [2.2.2] - 2026-12-12

### Fixed

- Stripped `curl-impersonate` built-in browser navigation headers (`Sec-Fetch-User`, `Upgrade-Insecure-Requests`, `Cache-Control`) on non-navigation API/fetch requests in `BinaryTlsTransport::sendViaCurlImpersonate()` so Anthropic's cross-site middleware does not reject `/v1/environment_providers/*` (Claude Code) and `/v1/design/*` requests with `403 cross_site_request`.

## [2.2.1] - 2026-12-12

### Added

- Added ModSecurity-safe protobuf RPC tunneling (`wrapFetch` base64 JSON wrapper + `ForwardsClaudeRequestBody` decoder via `X-Claude-Upstream-Content-Type`) so `application/proto` and `application/connect+proto` requests pass OWASP CRS rule `920420` without server changes.
- Added `/__claude_diag` diagnostic beacon and client-side WAF/5xx error reporting in `ClaudeBrowserPatchManager` and `ClaudeBrowserProxyController`.

### Fixed

- Stripped `data-ion-no-sidebar="visit"` and `data-ion-default-route-hint-outcome="no_cookie"` from proxied `claude-ai/v2` HTML `<head>` so the Ion/Hub chat runtime and composer mount cleanly.
- Added `sec-fetch-site` to `$allowedForward` in `ResolvesClaudeProxyContext::buildUpstreamHeaders()` so same-origin browser requests preserve `Sec-Fetch-Site: same-origin` upstream.

## [2.2.0] - 2026-12-11

### Added

- Added `BinaryTlsTransport` (`binary` transport driver via `proc_open()`) supporting standalone `curl-impersonate` and Go `utls` static binaries (`CLAUDE_MIRROR_TLS_BINARY`, `CLAUDE_MIRROR_TLS_BINARY_MODE`) without a Python/Node sidecar daemon.
- Added `deployment/nginx-voice.conf` template for Nginx WebSocket voice/dictation relay (`/__claude_voice_authorize` `auth_request` + `/api/ws/...` upgrade proxy).

### Fixed

- Captured Cloudflare edge continuity cookies (`__cf_bm`, `_cfuvid`, `__cfruid`) even on `HTTP 403` responses and added automatic one-shot retry in both `ClaudeBrowserProxyController` and `ClaudeApiProxyController`.
- Attached client session marker cookies (`lastActiveOrg`, `sessionKeyLC`, `sessionKeyV3LC`) on `302` redirects (`/` -> `/new`) in addition to `200` HTML responses.
- Dynamically aligned `sec-ch-ua*` client-hint headers with the active `User-Agent`, normalized `sec-fetch-site: cross-site` to `none`, and omitted `Origin` on `GET`/`HEAD` requests in `ResolvesClaudeProxyContext`.

## [2.1.0] - 2026-12-10

### Added

- Added a shared-hosting installer profile with a PHP HTTP/1.1 transport, Apache `.htaccess` setup, and optional configuration for dictation and Live Voice.
- Added native Apache WebSocket routes and a PHP authorization helper for cPanel hosting. The installer generates the private key and virtual-host include. The native setup uses no Caddy or Python.
- Added an optional Caddy WebSocket configuration for installations that already use Caddy.

### Fixed

- Removed browser navigation headers from server-side session verification. Fresh `calude.txt` imports were verified through the CLI and Apache admin upload.
- Preserved multipart uploads after PHP parses the original body and retained the content encoding of compressed chat requests.
- Released account slots when the browser disconnects or an upstream response fails, and kept explicit Laravel routes ahead of the proxy catch-all.
- Recognized Cloudflare challenge responses that identify themselves through headers.

### Verified

- Tested chat and history, PDF upload, virtual-microphone dictation, and WebRTC audio in both directions locally. The Apache voice test used the native setup.

## [2.0.0] - 2026-12-05

### Added
- **5-Menu Production Control Suite (`resources/views/partials/nav.php`):**
  - Unified Light-Mode navigation linking `Claude Web`, `Playground` (`/claude-mirror/playground`), `API Docs` (`/claude-mirror/api-docs` with local offline OpenAPI `3.1.0` Swagger UI), `Settings & Admin Dashboard` (`/claude-mirror/admin`), and searchable `Help & About` (`/claude-mirror/help`).
- **Dual-Protocol `/v1` API Gateway (`ClaudeGatewayService`, `ApiGatewayController`, `ClaudeModelCatalog`):**
  - Native Anthropic `POST /v1/messages`, OpenAI-compatible `POST /v1/chat/completions` adapter, `GET /v1/models`, and `GET /v1/capabilities`.
  - Stateful conversation continuity & auto-rebase via `claude_mirror_conversations`, image/binary uploads via `POST /claude-mirror/api/files`, and `ClaudeMirror::authenticateApiKeyUsing()` SaaS billing/auth hook.
- **Zero-Python Native HTTP/2 Streaming & Cloudflare Continuity:**
  - `GuzzleTransport` streams SSE via native PHP `curl_multi` with `CURL_HTTP_VERSION_2TLS` (avoiding Guzzle's HTTP/1.1 `StreamHandler` fallback) alongside optional `sidecar/claude_tls_relay.py`.
  - Automatic capture and scoped reuse of Cloudflare edge continuity cookies (`__cf_bm`, `_cfuvid`, `__cfruid`) in `MirrorCache`, plus one-shot stale `cf_clearance` self-healing in `ClaudeGatewayService`.
- **Per-Account `Edit` Drawer & Auto-Import (`AdminController` + `admin.php`):**
  - Drag/drop or `Ctrl+V` paste support for `calude.txt`, Cookie-Editor JSON exports (including UTF-8 BOM), Netscape cookies, and DevTools `cURL` commands.
  - Inline `Edit` drawer for updating account `name`, `user_agent` (with 1-click **Use Current Browser UA**), `cf_clearance`, and per-account proxy without re-importing `sessionKey`.
- **Help Portal & Beginner Setup Guide (`resources/views/help.php`):**
  - Expanded `/claude-mirror/help` with a 13-section interactive sticky sidebar TOC (`scroll-margin-top`, `IntersectionObserver`, search auto-reset), step-by-step `Cookie-Editor` JSON export walkthrough, HTTP/2 vs Sidecar guide, full `.env` reference, and `ClaudeMirror` SaaS hook documentation.
- **Static Asset Fallback Caching (`ClaudeBrowserProxyController`, `ClaudeApiProxyController`):**
  - Enabled disk static-asset caching cleanly when Redis is disabled or in database fallback mode (`shouldCacheStaticAssets()`), while safely reusing HTTP/2 `curl_multi` upstream transport for chat history rendering.
- **Universal Server & Dynamic Runtime Control:**
  - `php artisan claude-mirror:install`, `claude-mirror:server` (`apache`, `webuzo`, `nginx`, `litespeed`, `openlitespeed`, `caddy`, `frankenphp`, `octane`), and `claude-mirror:tokens:probe`.
  - Live database-backed overrides (`DynamicConfigService`) for transport, proxy, artifacts mode, Redis (`auto | enabled | disabled`), CORS, pool concurrency, and rate limiting.

### Security
- Protected `/claude-mirror/playground` and `claude_mirror_control` cookie issuance behind `AuthorizeAdmin`.
- Enforced fail-closed `401` on `/v1/*` and `/claude-mirror/api/*` in non-local/non-testing environments when neither `CLAUDE_MIRROR_API_KEY` nor `ClaudeMirror::authenticateApiKeyUsing()` is configured.
- Sanitized cookie headers and never rendered `sessionKey`, `cf_clearance`, or proxy secrets back into Admin HTML.
