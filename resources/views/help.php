<?php
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$baseRoot = rtrim($baseUrl, '/');
$v1Url = $baseRoot . ($navPaths['openai'] ?? '/v1');
$originRoot = rtrim($originUrl, '/');
$homeUrl = $baseRoot . ($navPaths['home'] ?? '/');
$adminUrl = $baseRoot . ($navPaths['admin'] ?? '/claude-mirror/admin');
$playgroundUrl = $baseRoot . ($navPaths['playground'] ?? '/claude-mirror/playground');
$apiDocsUrl = $baseRoot . ($navPaths['api_docs'] ?? '/claude-mirror/api-docs');
$openApiUrl = $baseRoot . ($navPaths['openapi'] ?? '/claude-mirror/openapi');
$helpUrl = $baseRoot . ($navPaths['help'] ?? '/claude-mirror/help');
$healthUrl = $baseRoot . ($navPaths['health'] ?? '/claude-mirror/health');
$diagUrl = $baseRoot . ($navPaths['diagnostics'] ?? '/claude-mirror/diagnostics');
$mirrorApiUrl = $baseRoot . ($navPaths['mirror_api'] ?? '/claude-mirror/api');

$transportDriver = (string) ($dynState['transport']['driver'] ?? 'guzzle');
$artifactsMode = (string) ($dynState['artifacts']['mode'] ?? 'subpath');
$poolStrategy = (string) ($dynState['pool']['strategy'] ?? 'least_busy');
$maxConcurrent = (int) ($dynState['pool']['max_concurrent_per_token'] ?? 5);
$cooldownSec = (int) ($dynState['pool']['cooldown_seconds'] ?? 60);
$readTimeout = (int) ($dynState['http']['read_timeout'] ?? 180);
$streamTimeout = (int) ($dynState['server']['stream_max_execution_time'] ?? 300);
$serverPlatform = (string) ($dynState['server']['platform'] ?? 'auto');
$redisMode = (string) ($dynState['redis']['enabled'] ?? 'auto');
$redisActive = (bool) ($cacheDiag['redis_active'] ?? false);
$cacheDriver = (string) ($cacheDiag['driver'] ?? 'fallback');
$corsEnabled = (bool) ($dynState['cors']['enabled'] ?? true);
$corsOrigins = (string) ($dynState['cors']['allowed_origins'] ?? '*');
$rlEnabled = (bool) ($dynState['rate_limit']['enabled'] ?? false);
$rlMax = (int) ($dynState['rate_limit']['max_attempts'] ?? 180);
$rlDecay = (int) ($dynState['rate_limit']['decay_seconds'] ?? 60);
$parsedHost = (string) (parse_url($originUrl, PHP_URL_HOST) ?: 'claude.example.com');
$http2Ready = !empty($curlHttp2Ready);

$cacheBadge = $redisActive
    ? 'Redis Active (' . ($cacheDiag['redis_ping'] ?? 'PONG') . ')'
    : 'Fallback (' . $cacheDriver . ' · mode: ' . $redisMode . ')';
$authBadge = $authEnabled ? 'API Key + Fail-Closed Active' : 'Local Open Mode (Set Keys in Prod)';
$transportBadge = $transportDriver === 'sidecar'
    ? 'sidecar (curl_cffi Chrome TLS)'
    : ('guzzle (' . ($http2Ready ? 'PHP curl_multi HTTP/2' : 'Standard Guzzle') . ')');
$corsRlBadge = ($corsEnabled ? "CORS: {$corsOrigins}" : 'CORS: Off') . ' · ' . ($rlEnabled ? "RL: {$rlMax}/{$rlDecay}s" : 'RL: Off');

$curlAnthropicSample = <<<SH
curl -N "{$v1Url}/messages" \\
  -H "Content-Type: application/json" \\
  -H "x-api-key: YOUR_CLAUDE_MIRROR_API_KEY" \\
  -H "anthropic-version: 2023-06-01" \\
  -d '{
    "model": "claude-sonnet-5-5",
    "max_tokens": 1024,
    "stream": true,
    "system": "Be concise and accurate.",
    "messages": [
      {"role": "user", "content": "Explain Laravel Claude Mirror in 3 sentences."}
    ]
  }'
SH;

$curlOpenAiSample = <<<SH
curl -N "{$v1Url}/chat/completions" \\
  -H "Content-Type: application/json" \\
  -H "Authorization: Bearer YOUR_CLAUDE_MIRROR_API_KEY" \\
  -d '{
    "model": "claude-sonnet-5-5",
    "stream": true,
    "messages": [
      {"role": "system", "content": "Reply concisely."},
      {"role": "user", "content": "Hello Claude via OpenAI adapter!"}
    ]
  }'
SH;

$pythonAnthropicSample = <<<PY
from anthropic import Anthropic

# Note: Anthropic SDK appends /v1/messages automatically, so omit /v1 here
client = Anthropic(
    base_url="{$baseRoot}",
    api_key="YOUR_CLAUDE_MIRROR_API_KEY",
)

with client.messages.stream(
    model="claude-sonnet-5-5",
    max_tokens=1024,
    messages=[{"role": "user", "content": "Write a Laravel route health check."}],
) as stream:
    for text in stream.text_stream:
        print(text, end="", flush=True)
PY;

$pythonOpenAiSample = <<<PY
from openai import OpenAI

# OpenAI-compatible JSON adapter running on your connected Claude accounts
client = OpenAI(
    base_url="{$v1Url}",
    api_key="YOUR_CLAUDE_MIRROR_API_KEY",
)

resp = client.chat.completions.create(
    model="claude-sonnet-5-5",  # or "sonnet", "opus", "haiku"
    messages=[{"role": "user", "content": "Summarize REST vs SSE in 2 bullets."}],
    extra_body={"one_shot": True},
)
print(resp.choices[0].message.content)
PY;

$nodeSample = <<<JS
import Anthropic from "@anthropic-ai/sdk";

const client = new Anthropic({
  baseURL: "{$baseRoot}",
  apiKey: "YOUR_CLAUDE_MIRROR_API_KEY",
});

const msg = await client.messages.create({
  model: "claude-sonnet-5-5",
  max_tokens: 1024,
  messages: [{ role: "user", content: "List 3 benefits of HTTP/2 SSE streaming." }],
});
console.log(msg.content[0].text);
JS;

$saasHookSample = <<<PHP
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Facades\ClaudeMirror;

public function boot(): void
{
    // 1. Validate per-customer SaaS API keys for /v1/* & /claude-mirror/api/*
    ClaudeMirror::authenticateApiKeyUsing(function (string \$key, Request \$request) {
        \$row = \App\Models\CustomerApiKey::query()
            ->where('token_hash', hash('sha256', \$key))
            ->where('active', true)
            ->first();

        return \$row ? ['user_id' => \$row->user_id, 'plan' => \$row->plan] : false;
    });

    // 2. Lock Admin Dashboard, Playground & Diagnostics to SaaS administrators
    ClaudeMirror::authorizeAdminUsing(fn (Request \$request): bool => (bool) \$request->user()?->is_admin);

    // 3. Optional hooks when hosting shared Claude Web UI inside your SaaS
    ClaudeMirror::shouldProxyRequestUsing(fn (Request \$request): bool => true);
    ClaudeMirror::resolveWebContextUsing(fn (Request \$request): ?array => null);
    ClaudeMirror::observeBackendStreamUsing(function (string \$event, array \$telemetry, Request \$request, string \$path, array \$ctx): void {
        // Meter usage on completed/failed events
    });
}
PHP;

$envTemplate = <<<ENV
# Master Switch & Features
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

# Production Security & Hosts (Always set these in production!)
CLAUDE_MIRROR_API_KEY=replace-with-strong-api-key
CLAUDE_MIRROR_ADMIN_KEY=replace-with-strong-admin-password
CLAUDE_MIRROR_ALLOWED_HOSTS={$parsedHost}

# Upstream & Transport (guzzle uses native Pure-PHP curl_multi HTTP/2 streaming)
CLAUDE_MIRROR_UPSTREAM=https://claude.ai
CLAUDE_MIRROR_USERCONTENT_UPSTREAM=https://www.claudeusercontent.com
CLAUDE_MIRROR_TRANSPORT=guzzle
CLAUDE_MIRROR_SIDECAR_URL=http://127.0.0.1:8789
CLAUDE_MIRROR_HTTP_PROXY=
CLAUDE_MIRROR_VERIFY_SSL=true

# Artifacts Mode (subpath for single-domain/localhost, subdomain for cross-origin isolation)
CLAUDE_MIRROR_ARTIFACTS_MODE=subpath
CLAUDE_MIRROR_USERCONTENT_DOMAIN=
CLAUDE_MIRROR_FRAME_DOMAIN=

# Token Pool & Timeouts
CLAUDE_MIRROR_POOL_STRATEGY=least_busy
CLAUDE_MIRROR_MAX_CONCURRENT_PER_TOKEN=5
CLAUDE_MIRROR_COOLDOWN_SECONDS=60
CLAUDE_MIRROR_REQUEST_TIMEOUT=120
CLAUDE_MIRROR_READ_TIMEOUT=180
CLAUDE_MIRROR_CONNECT_TIMEOUT=15

# Universal Server, CORS & Optional Rate Limiting (Live-editable in /claude-mirror/admin)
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

# Optional Dynamic Redis (auto uses Redis when reachable, falls back silently otherwise)
CLAUDE_MIRROR_REDIS_ENABLED=auto
CLAUDE_MIRROR_REDIS_CLIENT=auto
CLAUDE_MIRROR_REDIS_HOST=127.0.0.1
CLAUDE_MIRROR_REDIS_PORT=6379
CLAUDE_MIRROR_REDIS_PASSWORD=
CLAUDE_MIRROR_REDIS_DB=0
CLAUDE_MIRROR_CACHE_ASSETS_IN_REDIS=true
ENV;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light">
  <title>Laravel Claude Mirror — Complete Setup, Operations &amp; API Reference</title>
  <style>
    :root {
      color-scheme: light;
      --bg: #f8fafc; --card: #ffffff; --text: #0f172a; --muted: #475569; --soft: #64748b;
      --border: #e2e8f0; --accent: #c2410c; --accent-dark: #9a3412; --accent-bg: #fff7ed;
      --green: #059669; --green-bg: #ecfdf5; --blue: #1d4ed8; --blue-bg: #eff6ff;
      --warn: #b45309; --warn-bg: #fef3c7; --code-bg: #f8fafc;
    }
    * { box-sizing: border-box; }
    html { scroll-behavior: smooth; }
    body { margin: 0; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.6; }

    .layout { max-width: 1280px; margin: 22px auto 56px; padding: 0 20px; display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 22px; align-items: start; }
    .layout > main, .toc { min-width: 0; max-width: 100%; }
    .toc { position: sticky; top: 74px; background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 16px; max-height: calc(100vh - 94px); overflow-y: auto; }
    .toc-title { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--soft); font-weight: 700; margin: 0 0 10px 0; }
    .toc a { display: block; font-size: 13px; color: var(--muted); text-decoration: none; padding: 6px 9px; border-radius: 8px; margin-bottom: 2px; font-weight: 500; transition: background .12s ease, color .12s ease; }
    .toc a:hover, .toc a.active-link { background: var(--accent-bg); color: var(--accent); font-weight: 600; }
    section[id], .hero[id], .section-card[id] { scroll-margin-top: 78px; }
    .toc-search { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; margin-bottom: 12px; background: #fff; color: var(--text); }
    .toc-search:focus { outline: 2px solid rgba(194,65,12,0.18); border-color: var(--accent); }

    .hero { background: linear-gradient(135deg, #ffffff 0%, #fff7ed 55%, #ecfdf5 100%); border: 1px solid #fed7aa; border-radius: 16px; padding: 24px 26px; margin-bottom: 18px; }
    .hero-badge { display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; padding: 3px 10px; border-radius: 999px; background: var(--green-bg); color: #047857; border: 1px solid #a7f3d0; margin-bottom: 10px; }
    .hero h1 { margin: 0 0 8px 0; font-size: 22px; line-height: 1.25; }
    .hero p { margin: 0; color: var(--muted); font-size: 14px; max-width: 880px; }
    .hero-actions { margin-top: 16px; display: flex; gap: 10px; flex-wrap: wrap; }
    .hero-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px; font-size: 12px; font-weight: 600; text-decoration: none; background: var(--accent); color: #fff; border: 1px solid var(--accent); }
    .hero-btn:hover { background: var(--accent-dark); border-color: var(--accent-dark); }
    .hero-btn.secondary { background: #fff; color: var(--text); border: 1px solid #cbd5e1; }
    .hero-btn.secondary:hover { background: #f1f5f9; }

    .status-strip { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
    .stat-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 13px 15px; min-width: 0; }
    .stat-lbl { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--soft); font-weight: 700; }
    .stat-val { font-size: 13px; font-weight: 700; color: var(--text); margin-top: 4px; word-break: break-word; }

    .section-card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 22px; margin-bottom: 18px; min-width: 0; }
    .section-card h2 { margin: 0 0 6px 0; font-size: 18px; display: flex; align-items: center; justify-content: flex-start; flex-wrap: wrap; gap: 6px; }
    .section-card h2 > .tag, .box h3 > .tag { margin-left: auto; }
    .section-sub { margin: 0 0 14px 0; font-size: 13px; color: var(--muted); }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }

    .box { border: 1px solid var(--border); border-radius: 11px; padding: 14px 16px; background: #fcfcfd; min-width: 0; }
    .box h3 { margin: 0 0 8px 0; font-size: 14px; color: var(--text); display: flex; align-items: center; justify-content: flex-start; gap: 6px; flex-wrap: wrap; }
    .box p, .box li { font-size: 13px; color: var(--muted); margin: 0 0 6px 0; }
    .box ul, .box ol { margin: 6px 0 0 0; padding-left: 18px; }

    .step-card { border: 1px solid var(--border); border-left: 4px solid var(--accent); border-radius: 11px; padding: 15px 17px; background: #fff; margin-bottom: 12px; min-width: 0; max-width: 100%; }
    .step-title { font-size: 14px; font-weight: 700; color: var(--text); margin: 0 0 6px 0; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .step-num { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 999px; background: var(--accent); color: #fff; font-size: 11px; font-weight: 700; flex: 0 0 auto; }
    .step-card ol, .step-card ul { margin: 6px 0 0 0; padding-left: 20px; font-size: 13px; color: var(--muted); }
    .step-card li { margin-bottom: 5px; }

    .tag { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 600; }
    .tag-green { background: var(--green-bg); color: var(--green); }
    .tag-blue { background: var(--blue-bg); color: var(--blue); }
    .tag-orange { background: var(--accent-bg); color: var(--accent); }
    .tag-amber { background: var(--warn-bg); color: var(--warn); }
    .tag-slate { background: #f1f5f9; color: #334155; }

    .table-wrap { width: 100%; overflow-x: auto; margin-top: 8px; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; background: #fff; }
    th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--border); vertical-align: top; }
    th { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--soft); background: #f8fafc; }
    code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; background: #f1f5f9; color: #0f172a; padding: 2px 5px; border-radius: 5px; }
    .code-wrap { position: relative; margin-top: 8px; min-width: 0; max-width: 100%; }
    pre { background: #0f172a; color: #f8fafc; border-radius: 10px; padding: 14px; font-size: 12px; overflow: auto; margin: 0; line-height: 1.5; max-width: 100%; }
    pre code { background: transparent; color: inherit; padding: 0; }
    .copy-btn { position: absolute; top: 8px; right: 8px; background: #1e293b; color: #f8fafc; border: 1px solid #334155; border-radius: 6px; padding: 4px 9px; font-size: 11px; font-weight: 600; cursor: pointer; }
    .copy-btn:hover { background: #334155; }
    .inline-copy { margin-left: 6px; border: 1px solid var(--border); background: #fff; color: #334155; border-radius: 6px; padding: 2px 7px; font-size: 11px; cursor: pointer; font-weight: 600; }
    .inline-copy:hover { background: #f1f5f9; }

    .callout { padding: 12px 14px; border-radius: 10px; font-size: 13px; margin: 12px 0; border: 1px solid var(--border); background: #f8fafc; color: #334155; }
    .callout.info { background: var(--blue-bg); border-color: #bfdbfe; color: #1e40af; }
    .callout.warn { background: var(--warn-bg); border-color: #fde68a; color: #92400e; }
    .callout.ok { background: var(--green-bg); border-color: #a7f3d0; color: #065f46; }

    .pill { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 600; background: #ffedd5; color: #9a3412; }
    label.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); }
    .hidden-by-search { display: none !important; }
    #search_empty { display: none; padding: 24px; text-align: center; background: #fff; border: 1px dashed var(--border); border-radius: 12px; color: var(--muted); margin-bottom: 18px; }

    @media (max-width: 980px) {
      .layout { grid-template-columns: minmax(0, 1fr); }
      .toc { position: static; }
      .status-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .grid-3 { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 680px) {
      .layout { padding: 0 14px; }
      .status-strip, .grid-2 { grid-template-columns: minmax(0, 1fr); }
    }
  </style>
</head>
<body>
  <?php
    $activeMenu = 'help';
    $navBadge = 'Complete Documentation';
    $extraRightHtml = '<span class="pill">' . $e($authBadge) . '</span>';
    require __DIR__ . '/partials/nav.php';
  ?>

  <div class="layout">
    <aside class="toc">
      <label class="sr-only" for="help_search">Search documentation sections, routes, errors, or .env variables</label>
      <input id="help_search" class="toc-search" type="search" autocomplete="off" placeholder="Search guide, cookies, /v1, errors...">
      <div class="toc-title">Documentation Index</div>
      <a href="#architecture">1. Architecture &amp; How It Works</a>
      <a href="#where-is-what">2. Where Is Everything?</a>
      <a href="#features">3. All Features Matrix</a>
      <a href="#cookie-guide">4. Beginner Cookie &amp; Session Guide</a>
      <a href="#edit-clearance">5. Editing UA, cf_clearance &amp; Orgs</a>
      <a href="#transport-guide">6. Pure PHP vs Sidecar vs WARP</a>
      <a href="#settings-reference">7. Complete .env &amp; Settings Map</a>
      <a href="#runtime-vs-env">8. Live DB Overrides vs .env</a>
      <a href="#deployment">9. Webuzo, Nginx, Caddy &amp; Redis</a>
      <a href="#sdk-examples">10. Anthropic, OpenAI &amp; IDE SDKs</a>
      <a href="#saas-hooks">11. SaaS Multi-Tenant Hooks</a>
      <a href="#artisan-cli">12. Artisan CLI Reference</a>
      <a href="#troubleshooting">13. Troubleshooting &amp; Errors</a>
    </aside>

    <main>
      <section class="hero" id="about">
        <span class="hero-badge">Laravel Claude Mirror v2.0.0 · Dual /v1 Gateway · Native Pure PHP HTTP/2</span>
        <h1>Laravel Claude Mirror — Complete Reference, Setup &amp; Operations Guide</h1>
        <p>A complete self-hosted <strong>Claude.ai Web UI reverse proxy</strong>, <strong>Anthropic (<code>/v1/messages</code>) &amp; OpenAI-compatible (<code>/v1/chat/completions</code>) API gateway</strong>, <strong>Artifacts (<code>claudeusercontent.com</code>) origin isolator</strong>, <strong>encrypted multi-account session pool</strong>, <strong>interactive Playground</strong>, and <strong>offline Swagger OpenAPI 3.1 portal</strong> running inside Laravel on any web server (Apache/Webuzo, Nginx, LiteSpeed, Caddy, FrankenPHP, or Octane).</p>
        <div class="hero-actions">
          <a class="hero-btn" href="<?= $e($adminUrl) ?>">Open Admin &amp; Session Pool</a>
          <a class="hero-btn secondary" href="<?= $e($playgroundUrl) ?>">Launch /v1 Playground</a>
          <a class="hero-btn secondary" href="<?= $e($apiDocsUrl) ?>">Open Swagger API Docs</a>
          <a class="hero-btn secondary" href="<?= $e($homeUrl) ?>">Open Claude Web UI</a>
        </div>
      </section>

      <div class="status-strip">
        <div class="stat-card"><div class="stat-lbl">Active Origin</div><div class="stat-val"><?= $e($baseRoot) ?></div></div>
        <div class="stat-card"><div class="stat-lbl">Runtime / Server</div><div class="stat-val">PHP <?= $e(PHP_VERSION) ?> (<?= $e(PHP_SAPI) ?> · <?= $e($serverPlatform) ?>)</div></div>
        <div class="stat-card"><div class="stat-lbl">Session Pool</div><div class="stat-val"><?= $e($stats['active'] ?? 0) ?> / <?= $e($stats['total'] ?? 0) ?> Active (<?= $e($stats['cooldown'] ?? 0) ?> Cooldown)</div></div>
        <div class="stat-card"><div class="stat-lbl">Cache &amp; Redis</div><div class="stat-val"><?= $e($cacheBadge) ?></div></div>
        <div class="stat-card"><div class="stat-lbl">Transport Engine</div><div class="stat-val"><?= $e($transportBadge) ?></div></div>
        <div class="stat-card"><div class="stat-lbl">Artifacts Mode</div><div class="stat-val"><?= $e($artifactsMode) ?> · <?= $httpsDetected ? 'HTTPS Active' : 'HTTP Local' ?></div></div>
        <div class="stat-card"><div class="stat-lbl">API Security</div><div class="stat-val"><?= $e($authBadge) ?></div></div>
        <div class="stat-card"><div class="stat-lbl">CORS &amp; Rate Limit</div><div class="stat-val"><?= $e($corsRlBadge) ?></div></div>
      </div>

      <div id="search_empty">No sections or rows matched your search query. Clear the search box to show the full manual.</div>

      <!-- 1. Architecture -->
      <section class="section-card searchable" id="architecture" data-keywords="architecture overview pipeline prepareclaudemirrorruntime guzzle curl_multi artifacts rewriter">
        <h2>1. How Laravel Claude Mirror Works <span class="tag tag-green">Architecture</span></h2>
        <p class="section-sub">Understand how every browser page load, Artifact iframe, and programmatic <code>/v1</code> request flows safely from client to <code>claude.ai</code>.</p>
        <div class="grid-3">
          <div class="box">
            <h3>Layer 1: Runtime &amp; Auth Guard</h3>
            <p><code>PrepareClaudeMirrorRuntime</code> loads dynamic DB overrides per request, restores Apache <code>REDIRECT_HTTP_AUTHORIZATION</code> headers, scopes trusted reverse-proxy headers, applies dynamic CORS + <code>OPTIONS 204</code>, enforces optional rate limits, and disables <code>zlib.output_compression</code> for smooth SSE streaming.</p>
          </div>
          <div class="box">
            <h3>Layer 2: Dual Web &amp; API Engines</h3>
            <p>Browser requests pass through <code>ClaudeBrowserProxyController</code> &amp; <code>ClaudeApiProxyController</code> with <code>ClaudeUrlRewriter</code> and <code>ClaudeBrowserPatchManager</code> so Claude Web &amp; Artifacts run cleanly with zero overlay clutter. Programmatic calls enter <code>ClaudeGatewayService</code> via <code>/v1/messages</code> or <code>/v1/chat/completions</code>.</p>
          </div>
          <div class="box">
            <h3>Layer 3: HTTP/2 Pool &amp; Resilience</h3>
            <p><code>ClaudeTokenPoolManager</code> balances healthy accounts (<code>least_busy</code> / <code>round_robin</code> / <code>random</code>) with <code>org_id</code> affinity. <code>GuzzleTransport</code> streams SSE over native PHP <code>curl_multi</code> HTTP/2 ALPN, captures Cloudflare edge cookies (<code>__cf_bm</code>, <code>_cfuvid</code>), and auto-heals expired <code>cf_clearance</code> cookies once on 403.</p>
          </div>
        </div>
        <div class="callout info">
          <strong>Why Both <code>/v1/messages</code> and <code>/v1/chat/completions</code> Exist:</strong> Every request executes strictly against your connected <code>claude.ai</code> accounts and Claude models (<code>claude-sonnet-5-5</code>, <code>claude-opus-5-5</code>, <code>claude-haiku-5-5</code>). The OpenAI-compatible <code>/v1/chat/completions</code> endpoint acts as a universal JSON protocol adapter so tools expecting OpenAI format (Cursor, Continue, n8n, Open WebUI, OpenAI Python/Node SDKs) work with Claude without writing custom client code.
        </div>
      </section>

      <!-- 2. Where Is Everything -->
      <section class="section-card searchable" id="where-is-what" data-keywords="routes urls files locator admin playground swagger openapi health diagnostics config migrations">
        <h2>2. Where Is Everything? (Pages, Endpoints &amp; Package Files) <span class="tag tag-blue">Quick Locator</span></h2>
        <p class="section-sub">All URLs automatically adapt to your domain, reverse proxy, and configured route prefixes.</p>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Surface / Endpoint</th><th>Active URL</th><th>Purpose &amp; Access</th></tr></thead>
            <tbody>
              <tr class="searchable-row"><td><strong>Claude Web UI Proxy</strong></td><td><a href="<?= $e($homeUrl) ?>"><code><?= $e($homeUrl) ?></code></a> <button type="button" class="inline-copy" data-copy="<?= $e($homeUrl) ?>">Copy</button></td><td>Native Claude.ai frontend proxy (<code>/</code>, <code>/new</code>, <code>/chat/{id}</code>, <code>/project/{id}</code>, <code>/artifacts</code>, <code>/settings</code>). Can be disabled or prefixed in SaaS mode.</td></tr>
              <tr class="searchable-row"><td><strong>Admin &amp; Pool Dashboard</strong></td><td><a href="<?= $e($adminUrl) ?>"><code><?= $e($adminUrl) ?></code></a> <button type="button" class="inline-copy" data-copy="<?= $e($adminUrl) ?>">Copy</button></td><td>Import <code>calude.txt</code> / cookies, edit per-account UA &amp; <code>cf_clearance</code>, switch orgs, configure Redis/CORS/transport, inspect failures. Protected by <code>AuthorizeAdmin</code>.</td></tr>
              <tr class="searchable-row"><td><strong>Interactive Playground</strong></td><td><a href="<?= $e($playgroundUrl) ?>"><code><?= $e($playgroundUrl) ?></code></a> <button type="button" class="inline-copy" data-copy="<?= $e($playgroundUrl) ?>">Copy</button></td><td>Test Anthropic <code>/v1/messages</code> &amp; OpenAI <code>/v1/chat/completions</code> live with SSE streaming, attachments &amp; saved history. Protected by <code>AuthorizeAdmin</code>.</td></tr>
              <tr class="searchable-row"><td><strong>Swagger UI &amp; OpenAPI 3.1</strong></td><td><a href="<?= $e($apiDocsUrl) ?>"><code><?= $e($apiDocsUrl) ?></code></a> <button type="button" class="inline-copy" data-copy="<?= $e($apiDocsUrl) ?>">Copy</button></td><td>Offline-capable Swagger UI rendering live spec from <a href="<?= $e($openApiUrl) ?>"><code><?= $e($openApiUrl) ?></code></a> (append <code>?format=yaml</code> for YAML).</td></tr>
              <tr class="searchable-row"><td><strong>Help &amp; Setup Manual</strong></td><td><a href="<?= $e($helpUrl) ?>"><code><?= $e($helpUrl) ?></code></a> <button type="button" class="inline-copy" data-copy="<?= $e($helpUrl) ?>">Copy</button></td><td>This complete beginner-to-production manual with copyable commands, SDKs, and troubleshooting.</td></tr>
              <tr class="searchable-row"><td><strong><code>/v1</code> Gateway Base URL</strong></td><td><code><?= $e($v1Url) ?></code> <button type="button" class="inline-copy" data-copy="<?= $e($v1Url) ?>">Copy</button></td><td><code>/v1/messages</code> (Anthropic), <code>/v1/chat/completions</code> (OpenAI adapter), <code>/v1/models</code>, and <code>/v1/capabilities</code>.</td></tr>
              <tr class="searchable-row"><td><strong>Health &amp; Diagnostics JSON</strong></td><td><code><?= $e($healthUrl) ?></code> · <code><?= $e($diagUrl) ?></code></td><td><code>/health</code> gives public liveness/pool summary; <code>/diagnostics</code> returns full server/Redis/failure diagnostics behind <code>AuthorizeAdmin</code>.</td></tr>
              <tr class="searchable-row"><td><strong>Control &amp; Conversations API</strong></td><td><code><?= $e($mirrorApiUrl) ?>/*</code></td><td>Conversation CRUD, search, Markdown/JSON export, file uploads (<code>/files</code>), session &amp; runtime settings API behind <code>ProtectControlEndpoints</code>.</td></tr>
            </tbody>
          </table>
        </div>

        <h3 style="margin:18px 0 6px 0;font-size:14px;">Package Source Files &amp; What Each Controls</h3>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Package Path</th><th>Responsibility</th></tr></thead>
            <tbody>
              <tr class="searchable-row"><td><code>config/claude-mirror.php</code></td><td>All environment keys, route prefixes, transport defaults, pool concurrency, Artifacts domains, Redis, CORS, and rate limiting. Publish with <code>--tag=claude-mirror-config</code>.</td></tr>
              <tr class="searchable-row"><td><code>src/ClaudeMirror.php</code></td><td>Static SaaS hook registry (<code>authorizeAdminUsing</code>, <code>authenticateApiKeyUsing</code>, <code>resolveWebContextUsing</code>, <code>observeBackendStreamUsing</code>, etc.).</td></tr>
              <tr class="searchable-row"><td><code>src/Services/Transport/GuzzleTransport.php</code></td><td>Pure PHP HTTP/2 non-streaming transport + native <code>curl_multi</code> ALPN HTTP/2 SSE streamer (<code>sendWithCurlStream</code>).</td></tr>
              <tr class="searchable-row"><td><code>sidecar/claude_tls_relay.py</code></td><td>Optional Python <code>aiohttp</code> + <code>curl_cffi</code> Chrome TLS relay for datacenter VPS IPs facing strict JA3/JA4 challenges.</td></tr>
              <tr class="searchable-row"><td><code>src/Services/ClaudeTokenInputParser.php</code></td><td>Parses <code>calude.txt</code>, Cookie-Editor JSON exports (including UTF-8 BOM), Netscape cookies, DevTools <code>cURL</code>, HTTP <code>Cookie:</code> headers, or raw <code>sessionKey</code>.</td></tr>
              <tr class="searchable-row"><td><code>src/Services/ClaudeGatewayService.php</code></td><td>Normalizes Anthropic/OpenAI payloads, uploads attachments/images, manages <code>claude_mirror_conversations</code> continuity, streams SSE, and auto-heals stale <code>cf_clearance</code>.</td></tr>
              <tr class="searchable-row"><td><code>resources/deploy/</code></td><td>Apache/Webuzo <code>.htaccess</code>, Nginx server block, and Caddyfile templates. Publish with <code>--tag=claude-mirror-deploy</code>.</td></tr>
              <tr class="searchable-row"><td><code>database/migrations/</code></td><td>Encrypted <code>claude_mirror_tokens</code>, <code>claude_mirror_settings</code>, and <code>claude_mirror_conversations</code> tables across MySQL, MariaDB, PostgreSQL, and SQLite.</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- 3. All Features Matrix -->
      <section class="section-card searchable" id="features" data-keywords="features matrix artifacts subpath subdomain encryption pool conversations uploads openapi security">
        <h2>3. Complete Features Inventory <span class="tag tag-green">Full Parity</span></h2>
        <div class="grid-2">
          <div class="box searchable-row">
            <h3>Native Anthropic Messages API <span class="tag tag-orange">/v1/messages</span></h3>
            <ul>
              <li>Accepts <code>x-api-key</code> or <code>Authorization: Bearer</code>, system prompts, multi-turn messages, and <code>thinking</code> blocks.</li>
              <li>Full sync JSON (<code>content: [{type: "text", ...}]</code>) and Anthropic SSE lifecycle events (<code>message_start</code>, <code>content_block_delta</code>, <code>message_delta</code>, <code>message_stop</code>).</li>
              <li>Works directly with Claude Code CLI, official Anthropic Python/TypeScript SDKs, and custom clients.</li>
            </ul>
          </div>
          <div class="box searchable-row">
            <h3>OpenAI Compatibility Adapter <span class="tag tag-blue">/v1/chat/completions</span></h3>
            <ul>
              <li>Accepts standard OpenAI <code>messages</code> (<code>system</code>, <code>developer</code>, <code>user</code>, <code>assistant</code>, <code>tool</code>), <code>model</code> aliases, <code>stream: true</code>, and multimodal base64 images.</li>
              <li>Returns standard <code>chat.completion</code> JSON or <code>chat.completion.chunk</code> SSE + <code>data: [DONE]</code>.</li>
              <li>Always backed by your connected Claude accounts—never calls OpenAI servers.</li>
            </ul>
          </div>
          <div class="box searchable-row">
            <h3>Conversation Continuity &amp; History API <span class="tag tag-slate">/claude-mirror/api/*</span></h3>
            <ul>
              <li>Tracks local <code>cm_*</code> IDs mapped to upstream <code>claude.ai</code> conversation UUIDs &amp; leaf message UUIDs.</li>
              <li>Automatically matches repeated full-history SDK requests via transcript hashing so multi-turn follow-ups continue cleanly without duplicate chats.</li>
              <li>Supports search, JSON/Markdown export, deletion, and <code>one_shot: true</code> temporary chats.</li>
            </ul>
          </div>
          <div class="box searchable-row">
            <h3>Dual-Mode Artifacts Isolation <span class="tag tag-green">subpath | subdomain</span></h3>
            <ul>
              <li><code>subpath</code> (default): Rewrites <code>claudeusercontent.com</code> and <code>*.frame.claudeusercontent.com</code> under <code>/__claude_usercontent/*</code> and <code>/__claude_frame/{id}/*</code> for localhost/single domains.</li>
              <li><code>subdomain</code>: Serves dedicated usercontent and wildcard frame subdomains for full browser origin sandboxing in production.</li>
            </ul>
          </div>
          <div class="box searchable-row">
            <h3>Encrypted Multi-Account Pool <span class="tag tag-green">AES-256 Crypt</span></h3>
            <ul>
              <li>Encrypts <code>session_key</code>, <code>cf_clearance</code>, <code>proxy_url</code>, and <code>account_meta</code> at rest using Laravel <code>Crypt</code>.</li>
              <li>Atomic concurrent request slot acquisition, automatic <code>429</code>/<code>403</code> cooldown circuit-breaking, and multi-org switching (Free / Pro / Team / Enterprise / Max).</li>
            </ul>
          </div>
          <div class="box searchable-row">
            <h3>Fail-Closed Production Security <span class="tag tag-amber">Zero Leak</span></h3>
            <ul>
              <li>Blocks <code>/claude-mirror/admin</code>, <code>/claude-mirror/playground</code>, and <code>/claude-mirror/diagnostics</code> in production unless <code>CLAUDE_MIRROR_ADMIN_KEY</code> or <code>ClaudeMirror::authorizeAdminUsing()</code> passes.</li>
              <li>Requires <code>CLAUDE_MIRROR_API_KEY</code> or <code>authenticateApiKeyUsing()</code> for <code>/v1/*</code> and <code>/claude-mirror/api/*</code> outside <code>local/testing</code>.</li>
            </ul>
          </div>
        </div>
      </section>

      <!-- 4. Beginner Step-by-Step Cookie & Session Guide -->
      <section class="section-card searchable" id="cookie-guide" data-keywords="cookie-editor chrome install export calude.txt json curl paste drag drop sessionkey step by step beginner">
        <h2>4. Complete Beginner Guide: Installing Cookie-Editor, Exporting Cookies &amp; Connecting Claude <span class="tag tag-orange">Step-by-Step</span></h2>
        <p class="section-sub">Follow every step below in order—no prior developer experience needed. From installing the browser extension to seeing your active Claude account in Green.</p>

        <div class="step-card searchable-row">
          <div class="step-title"><span class="step-num">1</span> Install the Cookie-Editor Extension in Your Browser</div>
          <ol>
            <li>Open <strong>Google Chrome</strong>, <strong>Microsoft Edge</strong>, or <strong>Brave</strong> on your computer.</li>
            <li>Open the Chrome Web Store (<a href="https://chromewebstore.google.com" target="_blank" rel="noopener">chromewebstore.google.com</a>) and search for <strong><code>Cookie-Editor</code></strong> (the popular open-source extension by Moustachauve — on Firefox search Firefox Add-ons).</li>
            <li>Click <strong>Add to Chrome</strong> &rarr; <strong>Add Extension</strong> to install it.</li>
            <li>Click the <strong>Puzzle icon (Extensions)</strong> in the top-right corner of Chrome and click the <strong>Pin</strong> icon next to <strong>Cookie-Editor</strong> so its cookie icon stays visible on your toolbar.</li>
          </ol>
        </div>

        <div class="step-card searchable-row">
          <div class="step-title"><span class="step-num">2</span> Sign In to Official Claude.ai Normally</div>
          <ol>
            <li>Open a new browser tab and visit <strong><code>https://claude.ai</code></strong>.</li>
            <li>Log in with your Google/email account until you clearly see the main chat screen (<code>How can I help you today?</code>).</li>
            <li><em>Important:</em> If Cloudflare shows a "Verify you are human" checkbox during login, complete it normally in your browser first so your Claude session is active.</li>
          </ol>
        </div>

        <div class="step-card searchable-row">
          <div class="step-title"><span class="step-num">3</span> Export Cookies as JSON (or Save as <code>calude.txt</code>)</div>
          <ol>
            <li>While still on the active <strong><code>https://claude.ai</code></strong> browser tab, click the pinned <strong>Cookie-Editor</strong> icon in your toolbar.</li>
            <li>Click the <strong>Export</strong> button at the bottom of the Cookie-Editor popup.</li>
            <li>Select <strong>Export as JSON</strong> — this copies all Claude cookies (including <code>sessionKey</code>, <code>lastActiveOrg</code>, <code>routingHint</code>, <code>_cfuvid</code>, and <code>cf_clearance</code> if Cloudflare issued one) straight to your clipboard.</li>
            <li><em>Optional backup:</em> You can also paste that copied JSON into a Notepad file named <code>calude.txt</code> (or <code>claude-cookies.json</code>) on your computer—keep this file strictly private and never upload it to public Git repos.</li>
          </ol>
        </div>

        <div class="step-card searchable-row">
          <div class="step-title"><span class="step-num">4</span> Import Into Admin Dashboard (Drag &amp; Drop, File Upload, or 1-Paste)</div>
          <ol>
            <li>Open <a href="<?= $e($adminUrl) ?>"><strong>Settings &amp; Admin Dashboard</strong></a> (<code><?= $e($adminUrl) ?></code>) and look at the top-left <strong>Add / Update Claude Session</strong> card.</li>
            <li>Choose whichever is easiest for you:
              <ul>
                <li><strong>Fastest (Clipboard Paste):</strong> Simply click anywhere inside the <em>Quick Import</em> dropzone or paste box and press <strong><code>Ctrl+V</code></strong> (<code>Cmd+V</code> on Mac).</li>
                <li><strong>File Drag &amp; Drop:</strong> Drag your <code>calude.txt</code> / <code>.json</code> file directly onto the dashed dropzone box (or click <strong>Choose File</strong>).</li>
              </ul>
            </li>
            <li>Our smart parser immediately detects <code>sessionKey</code>, <code>lastActiveOrg</code>, your account label (from JWT <code>routingHint</code> or organization metadata), <code>cf_clearance</code> (if present), and auto-populates the fields.</li>
            <li>If <strong>Auto-verify &amp; configure immediately on file drop / paste</strong> is checked (default), it submits automatically, calls <code>https://claude.ai/api/organizations</code> to verify your organizations &amp; plan tier (<code>free</code>, <code>pro</code>, <code>team</code>, <code>max</code>), and marks your session <span class="tag tag-green">active</span>. Otherwise, click <strong>Verify &amp; Save Session</strong>.</li>
          </ol>
        </div>

        <div class="step-card searchable-row">
          <div class="step-title"><span class="step-num">5</span> Alternative Export Method: <code>Copy as cURL</code> (Includes Your Exact Browser <code>User-Agent</code>)</div>
          <p style="font-size:13px;color:var(--muted);margin:4px 0 6px 0;">Note that Cookie-Editor JSON exports contain cookies only—they do not include your browser's <code>User-Agent</code> header. If you also want your exact browser <code>User-Agent</code> extracted automatically in one paste:</p>
          <ol>
            <li>On <code>https://claude.ai</code>, press <strong><code>F12</code></strong> to open DevTools &rarr; switch to the <strong>Network</strong> tab.</li>
            <li>Refresh the page (<code>F5</code>) and click on any request named <code>organizations</code> (or <code>chat_conversations</code>).</li>
            <li>Right-click that request &rarr; <strong>Copy &rarr; Copy as cURL (bash)</strong>.</li>
            <li>Paste that cURL command directly into Admin's <strong><code>sessionKey, Cookie Header, or Cookie JSON Export</code></strong> box—the parser automatically extracts <code>sessionKey</code>, <code>cf_clearance</code>, <code>lastActiveOrg</code>, and your exact <code>User-Agent</code> together!</li>
          </ol>
        </div>

        <div class="callout ok">
          <strong>Supported Input Formats Summary:</strong> You can paste or upload (1) <strong>Cookie-Editor JSON arrays</strong> (<code>calude.txt</code>, including Windows UTF-8 BOM), (2) <strong>cURL (bash) commands</strong> from Chrome/Edge DevTools, (3) raw HTTP <strong><code>Cookie: sessionKey=...; ...</code></strong> headers, (4) <strong>Netscape <code>cookies.txt</code></strong> tab-separated exports, or (5) a bare <strong><code>sk-ant-sid01-...</code></strong> key. Pasting an updated export for the same <code>sessionKey</code> automatically updates the existing account row rather than creating duplicates.
        </div>
      </section>

      <!-- 5. Editing UA, cf_clearance & Multi-Org -->
      <section class="section-card searchable" id="edit-clearance" data-keywords="edit user-agent cf_clearance proxy switch org multi-account use current browser ua">
        <h2>5. Managing Stored Accounts: Inline <code>Edit</code> Drawer, <code>User-Agent</code>, <code>cf_clearance</code> &amp; Orgs <span class="tag tag-blue">Account Pool</span></h2>
        <p class="section-sub">Once an account is saved under <strong>Configured Claude Accounts</strong>, you never need to delete or re-paste <code>calude.txt</code> just to tweak its headers, proxy, or clearance cookie.</p>
        <div class="grid-2">
          <div class="box searchable-row">
            <h3>How to Edit UA, <code>cf_clearance</code> &amp; Proxy Without Re-Pasting <code>sessionKey</code></h3>
            <ol>
              <li>Scroll to <strong>Configured Claude Accounts</strong> in <a href="<?= $e($adminUrl) ?>">Admin</a> and click <strong>Edit</strong> on any row.</li>
              <li>Click <strong>Use Current Browser UA</strong> to auto-fill your active browser's exact <code>navigator.userAgent</code> string in one click.</li>
              <li>Optionally paste a fresh <code>cf_clearance</code> value (found in Browser DevTools &rarr; <strong>Application &rarr; Cookies &rarr; <code>https://claude.ai</code></strong>, only if Cloudflare issued one) or a per-account <code>proxy_url</code>.</li>
              <li>Leaving <code>cf_clearance</code> or <code>proxy_url</code> blank preserves your previously encrypted values safely—secret values are never printed back into HTML. Use the explicit <em>Clear saved...</em> checkboxes when you want to remove them.</li>
              <li>Check <strong>Verify account against <code>/api/organizations</code> right after saving</strong> and click <strong>Save Account Changes</strong>.</li>
            </ol>
          </div>
          <div class="box searchable-row">
            <h3>Multi-Organization Switching &amp; Multi-Account Rotation</h3>
            <ul>
              <li><strong>Switch Active Org:</strong> If your Claude login belongs to multiple organizations (e.g., a personal Free org and a paid Pro/Team workspace), use the dropdown under <strong>Active Org</strong> and click <strong>Switch</strong>—future conversations &amp; <code>/v1</code> calls will route to the chosen workspace automatically.</li>
              <li><strong>Multiple Accounts:</strong> Free <code>claude.ai</code> accounts hit rolling burst rate limits (<code>HTTP 429</code>) after rapid back-to-back calls. Add 2 or more accounts so <code>ClaudeTokenPoolManager</code> automatically puts rate-limited accounts on cooldown and rotates healthy accounts seamlessly.</li>
              <li><strong><code>Test</code> &amp; <code>Reset Pool Counters</code>:</strong> Click <strong>Test</strong> to manually verify &amp; wake an account immediately, or <strong>Reset Pool Counters</strong> to clear stuck concurrency slots/cooldowns across the pool.</li>
            </ul>
          </div>
        </div>
      </section>

      <!-- 6. Pure PHP vs Sidecar vs WARP -->
      <section class="section-card searchable" id="transport-guide" data-keywords="transport guzzle sidecar python curl_cffi warp proxy cloudflare 403 cf_clearance self-healing">
        <h2>6. Transport Modes Explained: Pure PHP HTTP/2 vs Sidecar vs WARP Proxy <span class="tag tag-green">Cloudflare Strategy</span></h2>
        <p class="section-sub">Choose the right transport mode for your server environment (all switchable live in Admin without code changes).</p>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Mode</th><th>How It Works</th><th>Best For / When to Use</th></tr></thead>
            <tbody>
              <tr class="searchable-row">
                <td><strong><code>guzzle</code> (Default · Zero Python)</strong></td>
                <td>Non-streaming requests use Guzzle cURL HTTP/2. Streaming SSE calls use native PHP <code>curl_multi</code> with <code>CURL_HTTP_VERSION_2TLS</code> (bypassing Guzzle's HTTP/1.1 <code>StreamHandler</code> limitation), automatically capture Cloudflare edge cookies (<code>__cf_bm</code>, <code>_cfuvid</code>), and auto-heal expired DB <code>cf_clearance</code> cookies on 403 retry.</td>
                <td><strong>Shared hosting, Webuzo, cPanel, and clean residential/ISP IPs</strong> where you want 100% Pure PHP Laravel without running extra Python services.</td>
              </tr>
              <tr class="searchable-row">
                <td><strong><code>guzzle</code> + SOCKS5 / WARP Proxy</strong></td>
                <td>Routes Pure PHP HTTP/2 requests through a local Cloudflare WARP SOCKS5 proxy (<code>socks5://127.0.0.1:40000</code>) or clean ISP/residential proxy configured globally in Admin or per account.</td>
                <td><strong>Cloud VPS servers</strong> (DigitalOcean, AWS, Contabo, Hostinger) whose datacenter IP gets strict Cloudflare checks while still wanting pure PHP without Python.</td>
              </tr>
              <tr class="searchable-row">
                <td><strong><code>sidecar</code> (Optional Python <code>curl_cffi</code>)</strong></td>
                <td>Forwards HTTP/SSE through <code>sidecar/claude_tls_relay.py</code> using <code>curl_cffi</code> Chrome BoringSSL TLS impersonation (<code>CLAUDE_MIRROR_IMPERSONATE=chrome</code>).</td>
                <td><strong>Strict VPS IPs</strong> that encounter Cloudflare TLS/JA3 challenges (`403`) on direct PHP OpenSSL sockets and cannot use a residential/WARP proxy. Run persistently via <code>systemd</code>/Supervisor.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- 7. Complete .env & Settings Reference -->
      <section class="section-card searchable" id="settings-reference" data-keywords="env configuration settings keys CLAUDE_MIRROR_API_KEY CLAUDE_MIRROR_ADMIN_KEY CLAUDE_MIRROR_REDIS CLAUDE_MIRROR_CORS CLAUDE_MIRROR_RATE_LIMIT">
        <h2>7. Every Configuration Key &amp; <code>.env</code> Variable Explained <span class="tag tag-amber">Complete Config Map</span></h2>
        <p class="section-sub">Settings tagged <span class="tag tag-green">Live Admin</span> can be updated instantaneously in <a href="<?= $e($adminUrl) ?>">Admin Dashboard</a> or via <code>PUT <?= $e($mirrorApiUrl) ?>/settings/runtime</code> without editing <code>.env</code> or restarting PHP.</p>
        <div class="table-wrap">
          <table>
            <thead><tr><th><code>.env</code> Key (<code>config/claude-mirror.php</code>)</th><th>Default</th><th>Description &amp; Production Guidance</th></tr></thead>
            <tbody>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_ENABLED</code></td><td><code>true</code> <span class="tag tag-slate">.env</span></td><td>Master switch to disable all package routes/features cleanly if needed.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_API_KEY</code></td><td><code>""</code> <span class="tag tag-slate">.env</span></td><td>Comma-separated secret key(s) for <code>Authorization: Bearer</code> or <code>x-api-key</code> on <code>/v1/*</code> &amp; <code>/claude-mirror/api/*</code>. <strong>Fails closed (401) in production if unset</strong> (unless custom <code>authenticateApiKeyUsing()</code> is registered).</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_ADMIN_KEY</code></td><td><code>""</code> <span class="tag tag-slate">.env</span></td><td>Admin password guarding <code>/claude-mirror/admin</code>, <code>/claude-mirror/playground</code>, and <code>/claude-mirror/diagnostics</code>. <strong>Fails closed (403) in production if unset</strong> unless <code>authorizeAdminUsing()</code> is set.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_ALLOWED_HOSTS</code></td><td><code>""</code> <span class="tag tag-green">Live Admin</span></td><td>Comma-separated allowed hostnames (e.g. <code>claude.example.com, *.example.com</code>). Prevents Host-header injection; leave blank only on localhost.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_TRANSPORT</code> / <code>SIDECAR_URL</code></td><td><code>guzzle</code> <span class="tag tag-green">Live Admin</span></td><td><code>guzzle</code> (Pure PHP HTTP/2) or <code>sidecar</code> + relay URL (default <code>http://127.0.0.1:8789</code>).</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_HTTP_PROXY</code> / <code>VERIFY_SSL</code></td><td><code>null</code> / <code>true</code> <span class="tag tag-green">Live Admin</span></td><td>Global outbound HTTP/HTTPS/SOCKS5/WARP proxy URL (e.g. <code>socks5://127.0.0.1:40000</code>). Never disable SSL in production.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_REQUEST_TIMEOUT</code> / <code>READ_TIMEOUT</code></td><td><code>120</code>s / <code><?= $e($readTimeout) ?></code>s <span class="tag tag-green">Live Admin</span></td><td>Standard HTTP timeout vs upstream SSE stream idle read timeout (<code>5–3600</code>s). Increase for long extended-thinking replies.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_ARTIFACTS_MODE</code> / <code>*_DOMAIN</code></td><td><code><?= $e($artifactsMode) ?></code> <span class="tag tag-green">Live Admin</span></td><td><code>subpath</code> (zero wildcard DNS) or <code>subdomain</code> paired with dedicated <code>CLAUDE_MIRROR_USERCONTENT_DOMAIN</code> &amp; <code>CLAUDE_MIRROR_FRAME_DOMAIN</code>.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_POOL_STRATEGY</code> / <code>COOLDOWN_SECONDS</code> / <code>MAX_CONCURRENT_PER_TOKEN</code></td><td><code><?= $e($poolStrategy) ?></code> / <code><?= $e($cooldownSec) ?></code>s / <code><?= $e($maxConcurrent) ?></code> <span class="tag tag-green">Live Admin</span></td><td>Account balancing strategy, 429/403 cooldown duration, and atomic concurrency cap per account.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_BLOCK_TELEMETRY</code></td><td><code>true</code> <span class="tag tag-green">Live Admin</span></td><td>Neutralizes upstream Anthropic/Datadog/Statsig RUM analytics beacons on Claude Web UI cleanly (204 No Content).</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_REDIS_ENABLED</code> / <code>CLIENT</code> / <code>HOST</code> / <code>PORT</code> / <code>DB</code> / <code>URL</code></td><td><code><?= $e($redisMode) ?></code> / <code>127.0.0.1:6379</code> <span class="tag tag-green">Live Admin</span></td><td>Dynamic Redis mode (<code>auto | enabled | disabled</code>), <code>phpredis</code> or pure-PHP <code>predis</code>, TCP host, Unix socket, or DSN URL. Falls back seamlessly when Redis is off.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_SERVER_PLATFORM</code> / <code>TRUST_PROXIES</code> / <code>FORCE_HTTPS</code></td><td><code><?= $e($serverPlatform) ?></code> / <code>true</code> / <code>auto</code> <span class="tag tag-green">Live Admin</span></td><td>Adapts reverse-proxy header trust (<code>X-Forwarded-*</code>, Cloudflare <code>CF-Visitor</code>), <code>zlib.output_compression=0</code>, and <code>STREAM_MAX_EXECUTION_TIME</code> (<code><?= $e($streamTimeout) ?></code>s).</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_CORS_ENABLED</code> / <code>ALLOWED_ORIGINS</code></td><td><code>true</code> / <code>*</code> <span class="tag tag-green">Live Admin</span></td><td>Handles browser <code>OPTIONS 204</code> preflight &amp; exposes <code>X-Mirror-Conversation-Id</code> and rate-limit headers.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_RATE_LIMIT_ENABLED</code> / <code>MAX_ATTEMPTS</code> / <code>DECAY_SECONDS</code></td><td><code>false</code> / <code><?= $e($rlMax) ?></code> / <code><?= $e($rlDecay) ?></code>s <span class="tag tag-green">Live Admin</span></td><td>Optional fixed-window gateway rate limiter returning standard <code>429</code> + <code>Retry-After</code> headers.</td></tr>
              <tr class="searchable-row"><td><code>CLAUDE_MIRROR_*_ENABLED</code> &amp; <code>CLAUDE_MIRROR_*_PREFIX</code></td><td>Enabled / <code>v1</code>, <code>claude-mirror/*</code> <span class="tag tag-slate">.env</span></td><td>Toggle or move any feature/prefix (e.g. set <code>CLAUDE_MIRROR_WEB_PROXY_ENABLED=false</code> in API-only SaaS apps so <code>/</code> stays yours).</td></tr>
            </tbody>
          </table>
        </div>
        <div class="code-wrap" style="margin-top:14px;">
          <button type="button" class="copy-btn" data-copy-target="env_template_pre">Copy .env Template</button>
          <pre id="env_template_pre"><code><?= $e($envTemplate) ?></code></pre>
        </div>
      </section>

      <!-- 8. Runtime vs .env -->
      <section class="section-card searchable" id="runtime-vs-env" data-keywords="runtime overrides database priority reset dynamicconfigservice settings">
        <h2>8. Live Database Overrides vs <code>.env</code> Precedence <span class="tag tag-blue">Zero Downtime</span></h2>
        <div class="grid-3">
          <div class="box searchable-row">
            <h3>Layer 1: <code>.env</code> Baseline</h3>
            <p>Loaded when Laravel boots. Controls static route prefixes, feature toggles, <code>CLAUDE_MIRROR_API_KEY</code>, and <code>CLAUDE_MIRROR_ADMIN_KEY</code>.</p>
          </div>
          <div class="box searchable-row">
            <h3>Layer 2: DB <code>runtime.overrides</code></h3>
            <p>Settings saved in <a href="<?= $e($adminUrl) ?>">Admin</a> (or <code>PUT <?= $e($mirrorApiUrl) ?>/settings/runtime</code>) override transport, proxy, Redis, Artifacts mode, CORS, and pool behavior immediately on every request.</p>
          </div>
          <div class="box searchable-row">
            <h3>Layer 3: One-Click Reset</h3>
            <p>Click <strong>Reset Overrides to .env Defaults</strong> in Admin (or send <code>DELETE <?= $e($mirrorApiUrl) ?>/settings/runtime</code>) anytime to revert cleanly back to <code>.env</code>.</p>
          </div>
        </div>
      </section>

      <!-- 9. Server Deployment -->
      <section class="section-card searchable" id="deployment" data-keywords="deployment webuzo apache nginx litespeed caddy frankenphp octane redis phpredis predis htaccess vhost sidecar systemd warp">
        <h2>9. Universal Production Deployment (Webuzo, Nginx, Caddy, Redis &amp; Optional Sidecar/WARP) <span class="tag tag-green">Server Agnostic</span></h2>
        <div class="grid-2">
          <div class="box searchable-row">
            <h3>Webuzo / Apache / Nginx / Caddy Setup CLI</h3>
            <p>Run inside your Laravel project root to auto-write unbuffered SSE &amp; <code>Authorization</code> forwarding rules into <code>public/.htaccess</code> or print VirtualHost configs:</p>
            <div class="code-wrap">
              <button type="button" class="copy-btn" data-copy-target="cli_server_pre">Copy</button>
              <pre id="cli_server_pre"><code># Recommended for Webuzo / Apache / LiteSpeed:
php artisan claude-mirror:install --server=webuzo
php artisan claude-mirror:server webuzo --write --vhost --domain=<?= $e($parsedHost) ?> --root=/home/USER/public_html/public

# Nginx, Caddy, FrankenPHP, or Octane:
php artisan claude-mirror:server nginx --vhost --domain=<?= $e($parsedHost) ?> --php-version=8.4
php artisan claude-mirror:server caddy --vhost --domain=<?= $e($parsedHost) ?>
php artisan claude-mirror:server octane --vhost</code></pre>
            </div>
          </div>
          <div class="box searchable-row">
            <h3>Webuzo Production Checklist &amp; Redis Notes</h3>
            <ul>
              <li><strong>Mandatory Production <code>.env</code>:</strong> Set <code>APP_ENV=production</code>, <code>APP_DEBUG=false</code>, strong <code>CLAUDE_MIRROR_ADMIN_KEY</code>, strong <code>CLAUDE_MIRROR_API_KEY</code>, and <code>CLAUDE_MIRROR_ALLOWED_HOSTS=<?= $e($parsedHost) ?></code>.</li>
              <li><strong>Redis Optional:</strong> Enable <code>phpredis</code> in Webuzo PHP Extensions or install <code>composer require predis/predis</code> and test in Admin via <strong>Test Redis Connection</strong>. If Redis is absent, leave <code>auto</code>/<code>disabled</code>—DB cache fallback works automatically.</li>
              <li><strong>Strict VPS IP Options:</strong> If your cloud VPS IP receives Cloudflare 403 on direct requests, either install official <code>cloudflare-warp</code> in proxy mode (<code>warp-cli mode proxy</code> &rarr; <code>socks5://127.0.0.1:40000</code> in Admin Global Proxy) OR run <code>python sidecar/claude_tls_relay.py</code> under systemd/Supervisor with <code>CLAUDE_MIRROR_TRANSPORT=sidecar</code>.</li>
            </ul>
          </div>
        </div>
      </section>

      <!-- 10. SDK Examples -->
      <section class="section-card searchable" id="sdk-examples" data-keywords="sdk curl python node anthropic openai cursor continue open webui n8n /v1/messages /v1/chat/completions">
        <h2>10. Anthropic, OpenAI &amp; IDE Integration Examples <span class="tag tag-blue">Copy &amp; Run</span></h2>
        <p class="section-sub">Use <code><?= $e($baseRoot) ?></code> for official Anthropic SDKs, and <code><?= $e($v1Url) ?></code> for OpenAI-compatible SDKs and AI IDEs (Cursor, Continue, Open WebUI, n8n).</p>
        <div class="grid-2">
          <div class="box searchable-row">
            <h3>cURL — Native Anthropic (<code>/v1/messages</code>)</h3>
            <div class="code-wrap">
              <button type="button" class="copy-btn" data-copy-target="sdk_ant_curl">Copy</button>
              <pre id="sdk_ant_curl"><code><?= $e($curlAnthropicSample) ?></code></pre>
            </div>
          </div>
          <div class="box searchable-row">
            <h3>cURL — OpenAI Compatibility Adapter (<code>/v1/chat/completions</code>)</h3>
            <div class="code-wrap">
              <button type="button" class="copy-btn" data-copy-target="sdk_oai_curl">Copy</button>
              <pre id="sdk_oai_curl"><code><?= $e($curlOpenAiSample) ?></code></pre>
            </div>
          </div>
          <div class="box searchable-row">
            <h3>Python — Official Anthropic SDK</h3>
            <div class="code-wrap">
              <button type="button" class="copy-btn" data-copy-target="sdk_ant_py">Copy</button>
              <pre id="sdk_ant_py"><code><?= $e($pythonAnthropicSample) ?></code></pre>
            </div>
          </div>
          <div class="box searchable-row">
            <h3>Python — OpenAI Compatible SDK</h3>
            <div class="code-wrap">
              <button type="button" class="copy-btn" data-copy-target="sdk_oai_py">Copy</button>
              <pre id="sdk_oai_py"><code><?= $e($pythonOpenAiSample) ?></code></pre>
            </div>
          </div>
        </div>
        <div class="box searchable-row" style="margin-top:14px;">
          <h3>Node.js / TypeScript — Anthropic SDK &amp; IDE / Tool Settings</h3>
          <div class="code-wrap">
            <button type="button" class="copy-btn" data-copy-target="sdk_node_pre">Copy</button>
            <pre id="sdk_node_pre"><code><?= $e($nodeSample) ?></code></pre>
          </div>
          <div class="callout" style="margin-bottom:0;">
            <strong>Using with Cursor, Continue, Open WebUI or n8n:</strong> Set OpenAI Base URL to <code><?= $e($v1Url) ?></code>, API Key to your <code>CLAUDE_MIRROR_API_KEY</code>, and Model ID to <code>claude-sonnet-5-5</code>, <code>claude-opus-5-5</code>, or <code>claude-haiku-5-5</code> (or standard aliases like <code>sonnet</code>, <code>opus</code>, <code>haiku</code>). For multi-turn state across single prompts, pass <code>"conversation_id": "cm_..."</code> (returned via JSON or the <code>X-Mirror-Conversation-Id</code> response header).
          </div>
        </div>
      </section>

      <!-- 11. SaaS Integration Hooks -->
      <section class="section-card searchable" id="saas-hooks" data-keywords="saas hooks claudemirror authorizeadminusing authenticateapikeyusing resolvewebcontextusing observebackendstreamusing unigpt">
        <h2>11. SaaS &amp; Multi-Tenant Integration Hooks (<code>ClaudeMirror</code>) <span class="tag tag-orange">For Host Apps</span></h2>
        <p class="section-sub">Register callbacks in your SaaS <code>AppServiceProvider</code> to isolate routes, authenticate per-customer API keys, gate Admin access, and meter streaming usage.</p>
        <div class="code-wrap">
          <button type="button" class="copy-btn" data-copy-target="saas_hooks_pre">Copy</button>
          <pre id="saas_hooks_pre"><code><?= $e($saasHookSample) ?></code></pre>
        </div>
        <div class="callout info">
          <strong>Route &amp; Migration Isolation:</strong> Set <code>CLAUDE_MIRROR_WEB_PROXY_ENABLED=false</code> in <code>.env</code> so your SaaS owns <code>/</code>, or call <code>ClaudeMirror::ignoreRoutes()</code> / <code>ClaudeMirror::ignoreMigrations()</code> inside <code>AppServiceProvider::register()</code> for complete manual control.
        </div>
      </section>

      <!-- 12. Artisan CLI -->
      <section class="section-card searchable" id="artisan-cli" data-keywords="artisan cli commands claude-mirror:install claude-mirror:token-add claude-mirror:token-list claude-mirror:tokens:probe claude-mirror:health claude-mirror:server">
        <h2>12. Artisan CLI Commands Quick Reference <span class="tag tag-slate">Terminal Tools</span></h2>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Command</th><th>Purpose &amp; Flags</th></tr></thead>
            <tbody>
              <tr class="searchable-row"><td><code>php artisan claude-mirror:install [--force] [--server=webuzo]</code></td><td>Publishes <code>config/claude-mirror.php</code>, runs package migrations, auto-generates <code>CLAUDE_MIRROR_API_KEY</code> in <code>.env</code> if absent, and optionally runs server setup.</td></tr>
              <tr class="searchable-row"><td><code>php artisan claude-mirror:token-add "{session_or_json}" [--name=] [--proxy=] [--skip-verify]</code></td><td>Parses a raw key, Cookie header, or JSON export string and verifies against <code>/api/organizations</code> before saving to DB.</td></tr>
              <tr class="searchable-row"><td><code>php artisan claude-mirror:token-list</code></td><td>Prints a table of all stored Claude accounts, active org UUIDs, plans, statuses, active slots, and total request counts.</td></tr>
              <tr class="searchable-row"><td><code>php artisan claude-mirror:tokens:probe [--id=]</code></td><td>Probes stored accounts live against <code>/api/organizations</code>, refreshes org metadata/plans, and wakes recovered cooldown tokens cleanly.</td></tr>
              <tr class="searchable-row"><td><code>php artisan claude-mirror:health [--json]</code></td><td>Audits upstream URL, PHP SAPI, transport driver, Artifacts mode, Redis/cache driver, locks, DB overrides, and token pool counts.</td></tr>
              <tr class="searchable-row"><td><code>php artisan claude-mirror:server {target} [--write] [--vhost] [--domain=] [--root=]</code></td><td>Writes <code>.htaccess</code> SSE + Bearer auth rules (<code>apache</code>, <code>webuzo</code>, <code>litespeed</code>, <code>openlitespeed</code>) or outputs Nginx/Caddy/FrankenPHP/Octane snippets.</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- 13. Troubleshooting -->
      <section class="section-card searchable" id="troubleshooting" data-keywords="troubleshooting errors 401 403 429 502 cloudflare sse buffering timeout redis artifacts subdomain iframe">
        <h2>13. Troubleshooting &amp; Error Resolution Matrix <span class="tag tag-amber">FAQ</span></h2>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Symptom / Error</th><th>Root Cause</th><th>Exact Solution</th></tr></thead>
            <tbody>
              <tr class="searchable-row"><td><strong><code>401 Unauthorized</code> even with valid API key</strong></td><td>Apache/Webuzo/FastCGI stripped the incoming <code>Authorization</code> header before PHP received it, or <code>CLAUDE_MIRROR_API_KEY</code> is unset in production.</td><td>Run <code>php artisan claude-mirror:server webuzo --write</code> (adds <code>HTTP_AUTHORIZATION</code> rewrite), ensure <code>CGIPassAuth On</code> in Apache vhost, and set <code>CLAUDE_MIRROR_API_KEY</code> in <code>.env</code>. Anthropic clients can also pass <code>x-api-key</code>.</td></tr>
              <tr class="searchable-row"><td><strong><code>403 Forbidden</code> on <code>/claude-mirror/admin</code> or <code>/playground</code> in production</strong></td><td>By design, production environments fail closed when <code>CLAUDE_MIRROR_ADMIN_KEY</code> (and <code>authorizeAdminUsing</code>) are unset.</td><td>Set a strong <code>CLAUDE_MIRROR_ADMIN_KEY</code> in <code>.env</code> (then sign in at <code>/claude-mirror/admin/login</code>) or register <code>ClaudeMirror::authorizeAdminUsing()</code> in your SaaS app.</td></tr>
              <tr class="searchable-row"><td><strong><code>403 Cloudflare challenged direct PHP request</code></strong></td><td>Expired stored <code>cf_clearance</code>, missing <code>ext-curl</code> HTTP/2 support, or strict cloud VPS datacenter IP.</td><td>First clear any old <code>cf_clearance</code> in Admin <strong>Edit</strong> (our gateway also auto-heals expired cookies once on 403 retry). If the VPS IP itself is blocked, set a WARP/ISP proxy in Admin or enable the <code>sidecar</code> transport driver.</td></tr>
              <tr class="searchable-row"><td><strong><code>HTTP 429: Rate limited. Please try again later.</code></strong></td><td>Connected free-tier <code>claude.ai</code> account reached upstream burst message quota, or Gateway rate limiter triggered.</td><td>Wait ~60s and run <code>php artisan claude-mirror:tokens:probe</code> (or add multiple Claude accounts for rotation). Check optional Gateway Rate Limit in Admin if <code>429 rate_limit_exceeded</code> appears with <code>Retry-After</code>.</td></tr>
              <tr class="searchable-row"><td><strong>SSE stream buffers until finished or times out at 60s</strong></td><td>Reverse proxy buffering, gzip compression, or short PHP/FastCGI timeout.</td><td>Verify <code>Disable Output Compression = true</code> and higher <code>SSE Read Timeout</code> / <code>SSE Max Exec</code> in Admin; verify Apache <code>no-gzip</code> / Nginx <code>fastcgi_buffering off</code> via <code>claude-mirror:server</code>.</td></tr>
              <tr class="searchable-row"><td><strong><code>502 Sidecar unreachable</code></strong></td><td><code>Transport Driver</code> is set to <code>sidecar</code>, but <code>claude_tls_relay.py</code> is not running on port <code>8789</code>.</td><td>Switch <code>Transport Driver</code> back to Pure PHP <code>guzzle</code> in Admin, or start/supervise <code>python sidecar/claude_tls_relay.py</code> cleanly.</td></tr>
              <tr class="searchable-row"><td><strong>Artifacts preview shows blank or blocked frame</strong></td><td><code>subdomain</code> mode selected without wildcard DNS / SSL for <code>*.frame</code> domain, or host missing from <code>CLAUDE_MIRROR_ALLOWED_HOSTS</code>.</td><td>Switch <code>Artifacts Mode</code> to <code>subpath</code> in Admin for instant single-domain compatibility, or ensure both UserContent &amp; wildcard Frame domains resolve to your app and are listed in Allowed Hosts.</td></tr>
              <tr class="searchable-row"><td><strong><code>Test Redis Connection</code> reports missing driver</strong></td><td>PHP lacks <code>ext-redis</code> and Composer does not include <code>predis/predis</code>.</td><td>Enable <code>phpredis</code> in Webuzo PHP Extensions or run <code>composer require predis/predis</code>—or leave Redis Mode on <code>auto</code>/<code>disabled</code> to use DB fallback seamlessly.</td></tr>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <script>
  (function () {
    var input = document.getElementById('help_search');
    var emptyNotice = document.getElementById('search_empty');
    var sections = Array.prototype.slice.call(document.querySelectorAll('main .searchable'));
    var tocLinks = Array.prototype.slice.call(document.querySelectorAll('.toc a[href^="#"]'));

    function setActiveToc(hash) {
      if (!hash) return;
      tocLinks.forEach(function (link) {
        link.classList.toggle('active-link', link.getAttribute('href') === hash);
      });
    }

    function scrollToTarget(hash, smooth) {
      if (!hash || hash.charAt(0) !== '#') return false;
      var target = document.getElementById(hash.slice(1));
      if (!target) return false;

      if (input && input.value.trim() !== '' && target.classList.contains('hidden-by-search')) {
        input.value = '';
        runFilter();
      }

      setActiveToc(hash);
      try {
        target.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
      } catch (_e) {
        target.scrollIntoView(true);
      }
      return true;
    }

    tocLinks.forEach(function (link) {
      link.addEventListener('click', function (ev) {
        var href = link.getAttribute('href');
        if (scrollToTarget(href, true)) {
          ev.preventDefault();
          if (window.history && window.history.pushState) {
            window.history.pushState(null, '', href);
          } else {
            window.location.hash = href;
          }
        }
      });
    });

    window.addEventListener('hashchange', function () {
      scrollToTarget(window.location.hash, true);
    });

    if ('IntersectionObserver' in window && sections.length > 0) {
      var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting && entry.target && entry.target.id) {
            setActiveToc('#' + entry.target.id);
          }
        });
      }, { rootMargin: '-88px 0px -65% 0px', threshold: 0.01 });

      sections.forEach(function (sec) {
        if (sec.id) observer.observe(sec);
      });
    }

    if (window.location.hash) {
      setTimeout(function () { scrollToTarget(window.location.hash, false); }, 20);
    } else if (tocLinks.length > 0) {
      setActiveToc(tocLinks[0].getAttribute('href'));
    }

    function runFilter() {
      var q = (input && input.value || '').trim().toLowerCase();
      var anyVisible = false;

      sections.forEach(function (sec) {
        var rows = Array.prototype.slice.call(sec.querySelectorAll('.searchable-row'));
        if (!q) {
          sec.classList.remove('hidden-by-search');
          rows.forEach(function (r) { r.classList.remove('hidden-by-search'); });
          anyVisible = true;
          return;
        }

        var secTitle = sec.querySelector('h2') ? sec.querySelector('h2').textContent : '';
        var secMeta = (sec.getAttribute('data-keywords') || '') + ' ' + secTitle;
        var headerHit = secMeta.toLowerCase().indexOf(q) !== -1;

        if (rows.length === 0) {
          var hit = (secMeta + ' ' + (sec.textContent || '')).toLowerCase().indexOf(q) !== -1;
          sec.classList.toggle('hidden-by-search', !hit);
          if (hit) anyVisible = true;
          return;
        }

        var matchedAnyRow = false;
        rows.forEach(function (r) {
          var rowHit = headerHit || (r.textContent || '').toLowerCase().indexOf(q) !== -1;
          r.classList.toggle('hidden-by-search', !rowHit);
          if (rowHit) matchedAnyRow = true;
        });
        sec.classList.toggle('hidden-by-search', !matchedAnyRow);
        if (matchedAnyRow) anyVisible = true;
      });

      if (emptyNotice) {
        emptyNotice.style.display = anyVisible ? 'none' : 'block';
      }
    }

    if (input) {
      input.addEventListener('input', runFilter);
    }

    function copyText(text, btn) {
      if (!text) return;
      var finish = function () {
        var prev = btn.textContent;
        btn.textContent = 'Copied!';
        setTimeout(function () { btn.textContent = prev; }, 1400);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(finish).catch(function () { fallbackCopy(text, finish); });
      } else {
        fallbackCopy(text, finish);
      }
    }

    function fallbackCopy(text, cb) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); } catch (_e) {}
      document.body.removeChild(ta);
      cb();
    }

    document.querySelectorAll('[data-copy-target]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var el = document.getElementById(btn.getAttribute('data-copy-target'));
        if (el) copyText(el.textContent || '', btn);
      });
    });

    document.querySelectorAll('[data-copy]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        copyText(btn.getAttribute('data-copy') || '', btn);
      });
    });
  })();
  </script>
</body>
</html>
