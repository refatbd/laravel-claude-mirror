<?php
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$csrfVal = '';
try {
    if (function_exists('request') && request()?->hasSession() && function_exists('csrf_token')) {
        $csrfVal = (string) csrf_token();
    }
} catch (\Throwable) {
    $csrfVal = '';
}
$csrf = $csrfVal !== '' ? '<input type="hidden" name="_token" value="' . $e($csrfVal) . '">' : '';

$transportDriver = (string) ($dynState['transport']['driver'] ?? ($config['transport']['driver'] ?? 'guzzle'));
$sidecarUrl = (string) ($dynState['transport']['sidecar_url'] ?? ($config['transport']['sidecar_url'] ?? 'http://127.0.0.1:8789'));
$httpProxy = (string) ($dynState['http']['proxy'] ?? ($config['http']['proxy'] ?? ''));
$httpTimeout = (int) ($dynState['http']['timeout'] ?? ($config['http']['timeout'] ?? 120));
$httpReadTimeout = (int) ($dynState['http']['read_timeout'] ?? ($config['http']['read_timeout'] ?? 180));
$artifactsMode = (string) ($dynState['artifacts']['mode'] ?? ($config['artifacts']['mode'] ?? 'subpath'));
$ucDomain = (string) ($dynState['artifacts']['usercontent_domain'] ?? ($config['artifacts']['usercontent_domain'] ?? ''));
$frameDomain = (string) ($dynState['artifacts']['frame_domain'] ?? ($config['artifacts']['frame_domain'] ?? ''));
$allowedHosts = implode(', ', (array) ($dynState['allowed_hosts'] ?? ($config['allowed_hosts'] ?? [])));
$blockTelemetry = (bool) ($dynState['browser']['block_telemetry'] ?? ($config['browser']['block_telemetry'] ?? true));

$redisEnabled = (string) ($dynState['redis']['enabled'] ?? ($config['redis']['enabled'] ?? 'auto'));
$redisClient = (string) ($dynState['redis']['client'] ?? 'auto');
$redisHost = (string) ($dynState['redis']['host'] ?? '');
$redisPort = (int) ($dynState['redis']['port'] ?? 6379);
$redisDb = (int) ($dynState['redis']['database'] ?? 0);
$redisUrl = (string) ($dynState['redis']['url'] ?? '');
$redisHasPw = (bool) ($dynState['redis']['has_password'] ?? false);
$redisPersistent = (bool) ($dynState['redis']['persistent'] ?? true);

$cacheStore = (string) ($dynState['cache']['store'] ?? '');
$modelsTtl = (int) ($dynState['cache']['models_ttl'] ?? 120);
$assetsInRedis = (bool) ($dynState['cache']['assets_in_redis'] ?? true);

$serverPlatform = (string) ($dynState['server']['platform'] ?? 'auto');
$forceHttps = (string) ($dynState['server']['force_https'] ?? 'auto');
$trustProxies = (bool) ($dynState['server']['trust_proxies'] ?? true);
$trustedProxies = (string) ($dynState['server']['trusted_proxies'] ?? '*');
$streamMaxExec = (int) ($dynState['server']['stream_max_execution_time'] ?? 300);
$disableOutputComp = (bool) ($dynState['server']['disable_output_compression'] ?? true);

$poolStrategy = (string) ($dynState['pool']['strategy'] ?? 'least_busy');
$cooldownSeconds = (int) ($dynState['pool']['cooldown_seconds'] ?? 60);
$maxConcurrent = (int) ($dynState['pool']['max_concurrent_per_token'] ?? 5);

$corsEnabled = (bool) ($dynState['cors']['enabled'] ?? true);
$corsOrigins = (string) ($dynState['cors']['allowed_origins'] ?? '*');
$rateLimitEnabled = (bool) ($dynState['rate_limit']['enabled'] ?? false);
$rateLimitMax = (int) ($dynState['rate_limit']['max_attempts'] ?? 180);
$rateLimitDecay = (int) ($dynState['rate_limit']['decay_seconds'] ?? 60);

$overridesActive = (int) ($dynState['overrides_active'] ?? 0);
$phpredisLoaded = (bool) ($cacheDiag['phpredis_loaded'] ?? extension_loaded('redis'));
$predisInstalled = (bool) ($cacheDiag['predis_installed'] ?? class_exists(\Predis\Client::class));
$locksSupported = (bool) ($cacheDiag['locks_supported'] ?? false);
$cacheDriver = (string) ($cacheDiag['driver'] ?? 'fallback');

$logoutHtml = '';
if (!empty($hasAdminAuth)) {
    $logoutHtml = '<form method="post" action="' . $e($adminUrl . '/logout') . '" class="inline-form">'
        . $csrf
        . '<button type="submit" class="btn">Logout</button>'
        . '</form>';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Claude Mirror Control Panel</title>
  <style>
    :root { --bg: #f8fafc; --card: #ffffff; --border: #e2e8f0; --text: #0f172a; --muted: #64748b; --accent: #c2410c; --accent-soft: #ffedd5; }
    * { box-sizing: border-box; }
    body { font-family: ui-sans-serif, system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); margin: 0; line-height: 1.45; }
    .wrap { max-width: 1220px; margin: 0 auto; padding: 22px 24px 36px; display: grid; gap: 18px; }
    .page-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; }
    h1 { font-size: 20px; margin: 0; }
    .sub { color: var(--muted); font-size: 13px; margin-top: 2px; }
    .actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 8px 13px; border-radius: 8px; border: 1px solid var(--border); background: var(--card); color: var(--text); text-decoration: none; font-size: 13px; font-weight: 600; cursor: pointer; line-height: 1.2; }
    .btn:hover { background: #f1f5f9; }
    .btn-primary { background: #0f172a; color: #fff; border-color: #0f172a; }
    .btn-primary:hover { background: #1e293b; }
    .btn-accent { background: var(--accent); color: #fff; border-color: var(--accent); }
    .btn-accent:hover { background: #9a3412; }
    .btn-danger { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    .btn-danger:hover { background: #fee2e2; }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 18px; min-width: 0; }
    .card-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
    .card h2 { font-size: 15px; margin: 0; }
    .grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
    .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 18px; }
    .grid-3 { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 18px; }
    .stat { padding: 13px 14px; border: 1px solid var(--border); border-radius: 10px; background: #fcfcfd; }
    .stat .k { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); font-weight: 600; }
    .stat .v { font-size: 20px; font-weight: 700; margin-top: 4px; font-variant-numeric: tabular-nums; }
    label { display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; color: #334155; margin: 11px 0 4px; }
    input, textarea, select { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; font-family: inherit; background: #fff; color: var(--text); }
    select { appearance: none; padding-right: 30px; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 9px center; }
    input:focus, textarea:focus, select:focus { outline: 2px solid rgba(194,65,12,0.18); border-color: var(--accent); }
    textarea { min-height: 82px; font-family: ui-monospace, SFMono-Regular, monospace; font-size: 12px; }
    .banner { padding: 11px 14px; border-radius: 10px; font-size: 13px; border: 1px solid; }
    .banner-success { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
    .banner-error { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
    .banner-warn { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid var(--border); vertical-align: middle; }
    th { font-size: 11px; text-transform: uppercase; color: var(--muted); letter-spacing: .03em; }
    .badge { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 600; background: #f1f5f9; color: #334155; }
    .badge-active { background: #dcfce7; color: #166534; }
    .badge-cooldown { background: #fef3c7; color: #92400e; }
    .badge-info { background: #eff6ff; color: #1d4ed8; }
    .badge-error { background: #fee2e2; color: #991b1b; margin-left: 4px; }
    .inline-form { display: inline-flex; gap: 6px; align-items: center; }
    .check-row { display: flex; align-items: center; gap: 8px; margin-top: 10px; font-size: 12px; text-transform: none; letter-spacing: 0; font-weight: 500; color: var(--text); }
    .check-row input { width: auto; }
    .fields-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; }
    .table-wrap { width: 100%; overflow-x: auto; }
    .nowrap { white-space: nowrap; font-variant-numeric: tabular-nums; }
    .diag-note { color: #b91c1c; font-size: 11px; margin-top: 4px; max-width: 280px; word-break: break-word; }
    .sub-note { color: var(--muted); font-size: 11px; margin-top: 2px; }
    .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0; }
    .dropzone { border: 1.5px dashed #cbd5e1; border-radius: 10px; padding: 10px 12px; background: var(--bg); margin-bottom: 10px; transition: border-color .15s, background .15s; }
    .dropzone.is-dragover { border-color: #0f172a; background: #f1f5f9; }
    .dropzone-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; }
    .file-input-hidden { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; pointer-events: none; }
    .detect-box { margin-top: 8px; padding: 8px 10px; border-radius: 8px; font-size: 12px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; display: none; }
    .detect-box.is-visible { display: block; }
    .kv-box { background: #f8fafc; border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px; font-family: ui-monospace, SFMono-Regular, monospace; font-size: 12px; line-height: 1.65; overflow-x: auto; }
    .kv-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap: 8px 28px; }
    .kv-row { display: flex; justify-content: space-between; align-items: baseline; gap: 14px; padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
    .kv-k { font-size: 11px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .03em; white-space: nowrap; }
    .kv-v { text-align: right; word-break: break-word; }
    .redis-status { margin-top: 10px; font-size: 12px; padding: 9px 12px; border-radius: 8px; border: 1px solid var(--border); background: #f8fafc; display: none; }
    .redis-status.is-visible { display: block; }
    .redis-status.is-ok { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
    .redis-status.is-err { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
    .form-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 16px; align-items: center; }
    .tok-meta-badges { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 5px; }
    .tok-edit-row { background: var(--bg); }
    .tok-edit-row[hidden] { display: none; }
    .tok-edit-panel { padding: 14px 16px; border: 1px solid var(--border); border-radius: 10px; background: var(--card); margin: 4px 0; }
    .tok-edit-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 6px; }
    .tok-edit-head strong { font-size: 13px; color: var(--text); }
    @media (max-width: 760px) {
      .tok-edit-panel { position: sticky; left: 0; max-width: calc(100vw - 68px); }
      .tok-edit-panel .fields-2 { grid-template-columns: 1fr; }
    }
    @media (max-width: 640px) { .wrap { padding: 14px; } }
  </style>
</head>
<body>
  <?php
    $activeMenu = 'admin';
    $navBadge = 'Claude Web + Dual /v1 Gateway';
    $extraRightHtml = $logoutHtml;
    require __DIR__ . '/partials/nav.php';
  ?>

  <div class="wrap">
    <div class="page-head">
      <div>
        <h1>Claude Mirror Control Panel</h1>
        <div class="sub">Official Claude.ai web reverse proxy, Anthropic/OpenAI <code>/v1</code> API gateway &amp; encrypted <code>sessionKey</code> pool</div>
      </div>
      <div class="actions">
        <a class="btn" href="<?= $e($navPaths['home'] ?? '/') ?>" target="_blank" rel="noopener">Open Claude UI</a>
        <a class="btn" href="<?= $e($healthUrl) ?>" target="_blank" rel="noopener">Health JSON</a>
        <a class="btn" href="<?= $e($navPaths['diagnostics'] ?? '/claude-mirror/diagnostics') ?>" target="_blank" rel="noopener">JSON Diagnostics</a>
      </div>
    </div>

    <?php if (empty($hasAdminAuth)): ?>
      <div class="banner banner-warn">
        Local setup mode: no <code>CLAUDE_MIRROR_ADMIN_KEY</code> or <code>ClaudeMirror::authorizeAdminUsing()</code> is set. Production environments fail closed (403) automatically.
      </div>
    <?php endif; ?>

    <?php if (is_array($flash)): ?>
      <div class="banner <?= $flash['type'] === 'success' ? 'banner-success' : 'banner-error' ?>">
        <?= $e($flash['message']) ?>
      </div>
    <?php endif; ?>

    <div class="grid-4">
      <div class="stat"><div class="k">Active Sessions</div><div class="v"><?= $e($stats['active']) ?> / <?= $e($stats['total']) ?></div></div>
      <div class="stat"><div class="k">In Cooldown</div><div class="v"><?= $e($stats['cooldown']) ?></div></div>
      <div class="stat"><div class="k">Active Requests</div><div class="v"><?= $e($stats['active_requests']) ?></div></div>
      <div class="stat"><div class="k">Lifetime Requests</div><div class="v"><?= $e($stats['total_requests'] ?? 0) ?></div></div>
    </div>

    <div class="grid-2">
      <div class="card" id="tok_card">
        <div class="card-head">
          <h2>Add / Update Claude Session</h2>
          <span class="badge">calude.txt / Cookie / cURL</span>
        </div>
        <form id="tok_form" method="post" action="<?= $e($adminUrl . '/tokens') ?>" enctype="multipart/form-data">
          <?= $csrf ?>
          <div id="tok_dropzone" class="dropzone">
            <div class="dropzone-row">
              <div>
                <div style="font-size:12px;font-weight:600;color:#334155;">Quick Import (<code>calude.txt</code> / Cookie JSON / cURL / Header)</div>
                <div class="sub-note">Drop a file, choose file, or press <code>Ctrl+V</code> to paste a file or full export text</div>
              </div>
              <label for="tok_session_file" class="btn" style="margin:0;width:auto;text-transform:none;">Choose File</label>
              <input id="tok_session_file" class="file-input-hidden" type="file" name="session_file" accept=".txt,.json,.har,text/plain,application/json">
            </div>
            <div id="tok_detect_status" class="detect-box" aria-live="polite"></div>
          </div>

          <label for="tok_name">Account Label</label>
          <input id="tok_name" type="text" name="name" autocomplete="off" placeholder="Auto-detected if blank (e.g. Personal Claude Pro)">

          <label for="tok_session_input">sessionKey, Cookie Header, or Cookie JSON Export</label>
          <textarea id="tok_session_input" name="session_input" autocomplete="off" placeholder="Paste sk-ant-sid..., Cookie: ..., cURL, or full calude.txt JSON export"></textarea>

          <label for="tok_cf_clearance">Optional cf_clearance Cookie</label>
          <input id="tok_cf_clearance" type="text" name="cf_clearance" autocomplete="off" placeholder="Auto-detected if present in export">

          <div class="fields-2">
            <div>
              <label for="tok_user_agent">Optional User-Agent Override</label>
              <input id="tok_user_agent" type="text" name="user_agent" autocomplete="off" placeholder="Auto-detected or default">
            </div>
            <div>
              <label for="tok_proxy_url">Optional Account Proxy</label>
              <input id="tok_proxy_url" type="text" name="proxy_url" autocomplete="off" placeholder="socks5://127.0.0.1:1080">
            </div>
          </div>

          <label class="check-row" for="tok_auto_submit"><input id="tok_auto_submit" type="checkbox" checked> Auto-verify &amp; configure immediately on file drop / paste</label>
          <label class="check-row" for="tok_skip_verify"><input id="tok_skip_verify" type="checkbox" name="skip_verify" value="1"> Skip live /api/organizations check on save</label>
          <div class="form-actions"><button type="submit" class="btn btn-primary">Verify &amp; Save Session</button></div>
        </form>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>Anthropic &amp; OpenAI API Gateway Configuration</h2>
          <span class="badge badge-info">Dual Protocol /v1</span>
        </div>
        <p class="sub" style="margin-top:0;">All requests are fulfilled strictly by your connected Claude (<code>claude.ai</code>) accounts &amp; Claude models. Alongside Anthropic's native <code>/v1/messages</code> endpoint, the OpenAI-compatible <code>/v1/chat/completions</code> endpoint acts as a universal JSON adapter so third-party IDEs (Cursor, Continue), tools (n8n, Open WebUI), and OpenAI SDKs can invoke Claude without code changes.</p>
        <div class="kv-box">
          <div><strong>Base URL (OpenAI SDK):</strong> <?= $e(rtrim($baseUrl, '/') . ($navPaths['openai'] ?? '/v1')) ?></div>
          <div><strong>Base URL (Anthropic SDK):</strong> <?= $e(rtrim($baseUrl, '/')) ?></div>
          <div><strong>API Key:</strong> <?= $e($apiKeyMasked) ?></div>
          <div><strong>Routes:</strong> <?= $e(($navPaths['openai'] ?? '/v1') . '/messages') ?>, <?= $e(($navPaths['openai'] ?? '/v1') . '/chat/completions') ?>, <?= $e(($navPaths['openai'] ?? '/v1') . '/models') ?></div>
          <div><strong>Web Proxy:</strong> <?= $e(rtrim($baseUrl, '/') . '/') ?> (Artifacts: <code><?= $e($artifactsMode) ?></code>)</div>
        </div>
        <div class="form-actions">
          <form method="post" action="<?= $e($adminUrl . '/tokens/reset-counters') ?>" class="inline-form">
            <?= $csrf ?>
            <button type="submit" class="btn">Reset Pool Counters</button>
          </form>
          <a class="btn" href="<?= $e($navPaths['playground'] ?? '/claude-mirror/playground') ?>">Open Playground</a>
          <a class="btn" href="<?= $e($navPaths['api_docs'] ?? '/claude-mirror/api-docs') ?>">Swagger API Docs</a>
          <a class="btn" href="<?= $e($navPaths['diagnostics'] ?? '/claude-mirror/diagnostics') ?>" target="_blank" rel="noopener">JSON Diagnostics</a>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h2>Runtime, Web Server &amp; Redis Readiness</h2>
        <span class="badge <?= $redisActive ? 'badge-active' : 'badge-info' ?>">
          <?= $redisActive ? 'Redis Active (' . $e($cacheDriver) . ')' : 'Fallback Store (' . $e($cacheDriver) . ')' ?>
        </span>
      </div>
      <div class="kv-grid">
        <div class="kv-row"><span class="kv-k">Web Server / SAPI</span><span class="kv-v"><?= $e($serverPlatform) ?> · PHP <?= $e(PHP_VERSION) ?> (<?= $e(PHP_SAPI) ?>)</span></div>
        <div class="kv-row"><span class="kv-k">HTTP Transport</span><span class="kv-v"><?= $e($transportDriver) ?><?= $transportDriver === 'sidecar' ? ' (' . $e($sidecarUrl) . ')' : '' ?></span></div>
        <div class="kv-row"><span class="kv-k">Proxy / HTTPS Origin</span><span class="kv-v"><?= $httpsDetected ? 'HTTPS' : 'HTTP' ?> (Origin: <code><?= $e($originUrl) ?></code>)</span></div>
        <div class="kv-row"><span class="kv-k">Artifacts Mode</span><span class="kv-v"><code><?= $e($artifactsMode) ?></code><?= $artifactsMode === 'subdomain' && $ucDomain !== '' ? ' · ' . $e($ucDomain) : '' ?></span></div>
        <div class="kv-row"><span class="kv-k">SSE Buffering</span><span class="kv-v"><?= $zlibCompression ? 'zlib On (disable recommended)' : 'Off (Unbuffered SSE Ready)' ?></span></div>
        <div class="kv-row"><span class="kv-k">Concurrency &amp; Locks</span><span class="kv-v"><?= $locksSupported ? 'Distributed Atomic Locks Ready' : 'Standard Cache Locks' ?></span></div>
        <div class="kv-row"><span class="kv-k">Redis Extensions</span><span class="kv-v"><?= $phpredisLoaded ? 'phpredis loaded' : 'no phpredis' ?> · <?= $predisInstalled ? 'predis ready' : 'no predis' ?></span></div>
        <div class="kv-row"><span class="kv-k">Production Setup CLI</span><span class="kv-v"><code>php artisan claude-mirror:server --write</code> / <code>--vhost</code></span></div>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h2>Dynamic Server, Proxy, Transport &amp; Redis Configuration</h2>
        <span class="badge <?= $overridesActive > 0 ? 'badge-active' : '' ?>">
          <?= $overridesActive > 0 ? $e($overridesActive) . ' DB Overrides Active' : 'Using .env / Config Defaults' ?>
        </span>
      </div>
      <p class="sub" style="margin-top:0;">Adjust transport, artifacts mode, reverse-proxy trust, Redis caching, pool routing, CORS, and gateway rate limiting dynamically without editing code or leaving defaults hardcoded.</p>

      <form id="runtime_settings_form" method="post" action="<?= $e($adminUrl . '/settings') ?>">
        <?= $csrf ?>
        <input type="hidden" name="_gateway_controls" value="1">
        <div class="grid-3">
          <div>
            <label for="set_transport_driver">HTTP/TLS Transport Driver</label>
            <select id="set_transport_driver" name="transport_driver">
              <option value="guzzle" <?= $transportDriver === 'guzzle' ? 'selected' : '' ?>>guzzle (Direct PHP / Proxy)</option>
              <option value="php_stream" <?= $transportDriver === 'php_stream' ? 'selected' : '' ?>>php_stream (PHP HTTP/1.1)</option>
              <option value="sidecar" <?= $transportDriver === 'sidecar' ? 'selected' : '' ?>>sidecar (Python curl_cffi Chrome TLS Relay)</option>
            </select>

            <label for="set_sidecar_url">Sidecar Relay URL</label>
            <input id="set_sidecar_url" type="text" name="sidecar_url" autocomplete="off" value="<?= $e($sidecarUrl) ?>">

            <label for="set_http_proxy">Global Upstream Proxy (HTTP / SOCKS5 / WARP)</label>
            <input id="set_http_proxy" type="text" name="http_proxy" autocomplete="off" value="<?= $e($httpProxy) ?>" placeholder="socks5://127.0.0.1:40000">

            <label for="set_artifacts_mode">Artifacts Mode</label>
            <select id="set_artifacts_mode" name="artifacts_mode">
              <option value="subpath" <?= $artifactsMode === 'subpath' ? 'selected' : '' ?>>subpath (Single-domain / Localhost)</option>
              <option value="subdomain" <?= $artifactsMode === 'subdomain' ? 'selected' : '' ?>>subdomain (Dedicated usercontent + *.frame domains)</option>
            </select>

            <label for="set_usercontent_domain">Subdomain: UserContent Domain</label>
            <input id="set_usercontent_domain" type="text" name="usercontent_domain" autocomplete="off" value="<?= $e($ucDomain) ?>" placeholder="claudeusercontent.example.com">

            <label for="set_frame_domain">Subdomain: Frame Base Domain</label>
            <input id="set_frame_domain" type="text" name="frame_domain" autocomplete="off" value="<?= $e($frameDomain) ?>" placeholder="frame.example.com">

            <label for="set_allowed_hosts">Allowed Hostnames (blank = all)</label>
            <input id="set_allowed_hosts" type="text" name="allowed_hosts" autocomplete="off" value="<?= $e($allowedHosts) ?>" placeholder="claude.example.com, 127.0.0.1">
          </div>

          <div>
            <label for="set_server_platform">Web Server Platform</label>
            <select id="set_server_platform" name="server_platform">
              <option value="auto" <?= $serverPlatform === 'auto' ? 'selected' : '' ?>>Auto-detect any server</option>
              <option value="apache" <?= $serverPlatform === 'apache' ? 'selected' : '' ?>>Apache (mod_php / PHP-FPM)</option>
              <option value="webuzo" <?= $serverPlatform === 'webuzo' ? 'selected' : '' ?>>Webuzo Panel (Apache + PHP-FPM)</option>
              <option value="nginx" <?= $serverPlatform === 'nginx' ? 'selected' : '' ?>>Nginx + PHP-FPM</option>
              <option value="litespeed" <?= $serverPlatform === 'litespeed' ? 'selected' : '' ?>>LiteSpeed Enterprise</option>
              <option value="openlitespeed" <?= $serverPlatform === 'openlitespeed' ? 'selected' : '' ?>>OpenLiteSpeed</option>
              <option value="caddy" <?= $serverPlatform === 'caddy' ? 'selected' : '' ?>>Caddy Web Server</option>
              <option value="frankenphp" <?= $serverPlatform === 'frankenphp' ? 'selected' : '' ?>>FrankenPHP</option>
              <option value="octane" <?= $serverPlatform === 'octane' ? 'selected' : '' ?>>Laravel Octane</option>
            </select>

            <label for="set_force_https">HTTPS Scheme Handling</label>
            <select id="set_force_https" name="server_force_https">
              <option value="auto" <?= $forceHttps === 'auto' ? 'selected' : '' ?>>Auto (Detect TLS / X-Forwarded-Proto)</option>
              <option value="true" <?= $forceHttps === 'true' ? 'selected' : '' ?>>Force HTTPS URLs</option>
              <option value="false" <?= $forceHttps === 'false' ? 'selected' : '' ?>>Force HTTP URLs</option>
            </select>

            <label for="set_trusted_proxies">Trusted Proxies (* or CIDRs)</label>
            <input id="set_trusted_proxies" type="text" name="server_trusted_proxies" autocomplete="off" value="<?= $e($trustedProxies) ?>">

            <div class="fields-2">
              <div>
                <label for="set_http_timeout">Request Timeout (sec)</label>
                <input id="set_http_timeout" type="number" name="http_timeout" min="5" max="3600" autocomplete="off" value="<?= $e($httpTimeout) ?>">
              </div>
              <div>
                <label for="set_read_timeout">SSE Read Timeout (sec)</label>
                <input id="set_read_timeout" type="number" name="http_read_timeout" min="5" max="3600" autocomplete="off" value="<?= $e($httpReadTimeout) ?>">
              </div>
            </div>

            <div class="fields-2">
              <div>
                <label for="set_stream_timeout">SSE Max Exec (0=unlim)</label>
                <input id="set_stream_timeout" type="number" name="server_stream_max_execution_time" min="0" max="3600" autocomplete="off" value="<?= $e($streamMaxExec) ?>">
              </div>
              <div>
                <label for="set_models_ttl">Models Cache TTL (sec)</label>
                <input id="set_models_ttl" type="number" name="cache_models_ttl" min="0" max="86400" autocomplete="off" value="<?= $e($modelsTtl) ?>">
              </div>
            </div>

            <label for="set_cache_store">Laravel Cache Store Override</label>
            <input id="set_cache_store" type="text" name="cache_store" autocomplete="off" value="<?= $e($cacheStore) ?>" placeholder="Auto (leave blank unless pinning)">

            <label for="set_pool_strategy">Token Pool Strategy</label>
            <select id="set_pool_strategy" name="pool_strategy">
              <option value="least_busy" <?= $poolStrategy === 'least_busy' ? 'selected' : '' ?>>least_busy</option>
              <option value="round_robin" <?= $poolStrategy === 'round_robin' ? 'selected' : '' ?>>round_robin</option>
              <option value="random" <?= $poolStrategy === 'random' ? 'selected' : '' ?>>random</option>
            </select>

            <div class="fields-2">
              <div>
                <label for="set_cooldown_seconds">Cooldown (sec)</label>
                <input id="set_cooldown_seconds" type="number" name="cooldown_seconds" min="5" max="86400" autocomplete="off" value="<?= $e($cooldownSeconds) ?>">
              </div>
              <div>
                <label for="set_max_concurrent">Max Concurrent / Token</label>
                <input id="set_max_concurrent" type="number" name="max_concurrent_per_token" min="1" max="100" autocomplete="off" value="<?= $e($maxConcurrent) ?>">
              </div>
            </div>
          </div>

          <div>
            <div class="fields-2">
              <div>
                <label for="set_redis_enabled">Redis Mode</label>
                <select id="set_redis_enabled" name="redis_enabled">
                  <option value="auto" <?= $redisEnabled === 'auto' ? 'selected' : '' ?>>auto (if configured)</option>
                  <option value="enabled" <?= $redisEnabled === 'enabled' ? 'selected' : '' ?>>enabled</option>
                  <option value="disabled" <?= $redisEnabled === 'disabled' ? 'selected' : '' ?>>disabled</option>
                </select>
              </div>
              <div>
                <label for="set_redis_client">Redis Client</label>
                <select id="set_redis_client" name="redis_client">
                  <option value="auto" <?= $redisClient === 'auto' ? 'selected' : '' ?>>auto (phpredis/predis)</option>
                  <option value="phpredis" <?= $redisClient === 'phpredis' ? 'selected' : '' ?>>phpredis</option>
                  <option value="predis" <?= $redisClient === 'predis' ? 'selected' : '' ?>>predis</option>
                </select>
              </div>
            </div>

            <label for="set_redis_host">Redis Host / Socket</label>
            <input id="set_redis_host" type="text" name="redis_host" autocomplete="off" value="<?= $e($redisHost) ?>" placeholder="127.0.0.1 or /var/run/redis/redis.sock">

            <div class="fields-2">
              <div>
                <label for="set_redis_port">Redis Port</label>
                <input id="set_redis_port" type="number" name="redis_port" min="1" max="65535" autocomplete="off" value="<?= $e($redisPort) ?>">
              </div>
              <div>
                <label for="set_redis_db">Redis DB</label>
                <input id="set_redis_db" type="number" name="redis_database" min="0" max="15" autocomplete="off" value="<?= $e($redisDb) ?>">
              </div>
            </div>

            <label for="set_redis_url">Redis URL (Optional DSN)</label>
            <input id="set_redis_url" type="text" name="redis_url" autocomplete="off" value="<?= $e($redisUrl) ?>" placeholder="redis://127.0.0.1:6379/0">

            <label for="set_redis_password">Redis Password<?= $redisHasPw ? ' (currently saved)' : '' ?></label>
            <input id="set_redis_password" type="password" name="redis_password" autocomplete="new-password" placeholder="Optional Redis AUTH password">
            <label class="check-row" for="set_clear_redis_pw">
              <input id="set_clear_redis_pw" type="checkbox" name="clear_redis_password" value="1"> Clear saved Redis password
            </label>

            <label for="set_cors_origins">Allowed CORS Origins (* or comma-separated)</label>
            <input id="set_cors_origins" type="text" name="cors_allowed_origins" autocomplete="off" value="<?= $e($corsOrigins) ?>">

            <div class="fields-2">
              <div>
                <label for="set_rl_max">Rate Limit Max Req</label>
                <input id="set_rl_max" type="number" name="rate_limit_max_attempts" min="1" max="100000" autocomplete="off" value="<?= $e($rateLimitMax) ?>">
              </div>
              <div>
                <label for="set_rl_decay">Window (sec)</label>
                <input id="set_rl_decay" type="number" name="rate_limit_decay_seconds" min="1" max="86400" autocomplete="off" value="<?= $e($rateLimitDecay) ?>">
              </div>
            </div>
          </div>
        </div>

        <div class="grid-3" style="margin-top:8px;">
          <div>
            <input type="hidden" name="block_telemetry" value="0">
            <label class="check-row" for="set_block_telemetry"><input id="set_block_telemetry" type="checkbox" name="block_telemetry" value="1" <?= $blockTelemetry ? 'checked' : '' ?>> Block Claude.ai telemetry &amp; RUM beacons</label>
            <input type="hidden" name="redis_persistent" value="0">
            <label class="check-row" for="set_redis_persistent"><input id="set_redis_persistent" type="checkbox" name="redis_persistent" value="1" <?= $redisPersistent ? 'checked' : '' ?>> Persistent Redis connections</label>
          </div>
          <div>
            <input type="hidden" name="cache_assets_in_redis" value="0">
            <label class="check-row" for="set_assets_redis"><input id="set_assets_redis" type="checkbox" name="cache_assets_in_redis" value="1" <?= $assetsInRedis ? 'checked' : '' ?>> Store static assets in Redis when active</label>
            <input type="hidden" name="server_trust_proxies" value="0">
            <label class="check-row" for="set_trust_proxies"><input id="set_trust_proxies" type="checkbox" name="server_trust_proxies" value="1" <?= $trustProxies ? 'checked' : '' ?>> Trust reverse-proxy headers (X-Forwarded-*)</label>
          </div>
          <div>
            <input type="hidden" name="server_disable_output_compression" value="0">
            <label class="check-row" for="set_disable_zlib"><input id="set_disable_zlib" type="checkbox" name="server_disable_output_compression" value="1" <?= $disableOutputComp ? 'checked' : '' ?>> Disable zlib output compression during SSE</label>
            <input type="hidden" name="cors_enabled" value="0">
            <label class="check-row" for="set_cors_enabled"><input id="set_cors_enabled" type="checkbox" name="cors_enabled" value="1" <?= $corsEnabled ? 'checked' : '' ?>> Enable dynamic API CORS &amp; preflight headers</label>
            <input type="hidden" name="rate_limit_enabled" value="0">
            <label class="check-row" for="set_rl_enabled"><input id="set_rl_enabled" type="checkbox" name="rate_limit_enabled" value="1" <?= $rateLimitEnabled ? 'checked' : '' ?>> Enable optional gateway rate limiting</label>
          </div>
        </div>

        <div class="form-actions">
          <button type="submit" class="btn btn-primary">Save Settings</button>
          <button type="button" id="btn_test_redis" class="btn">Test Redis Connection</button>
        </div>
        <div id="redis_test_output" class="redis-status" aria-live="polite"></div>
      </form>

      <form method="post" action="<?= $e($adminUrl . '/runtime/reset') ?>" style="margin-top:10px;">
        <?= $csrf ?>
        <button type="submit" class="btn">Reset Overrides to .env Defaults</button>
      </form>
    </div>

    <div class="card">
      <div class="card-head">
        <h2>Configured Claude Accounts</h2>
        <span class="badge"><?= $e($tokens->count()) ?> stored</span>
      </div>
      <?php if ($tokens->isEmpty()): ?>
        <p class="sub">No Claude sessions stored yet.</p>
      <?php else: ?>
        <div class="table-wrap">
        <table>
          <thead><tr><th>ID</th><th>Name</th><th>Plan</th><th>Active Org</th><th>Status</th><th>Active / Total</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($tokens as $tok): ?>
              <?php
                $orgs = (array) ($tok->account_meta['organizations'] ?? []);
                $hasCf = !empty($tok->cf_clearance);
                $hasUa = !empty($tok->user_agent);
                $hasProxy = !empty($tok->proxy_url);
              ?>
              <tr>
                <td>#<?= $e($tok->id) ?></td>
                <td>
                  <div><?= $e($tok->name ?: 'Claude Account') ?></div>
                  <div class="tok-meta-badges">
                    <span class="badge <?= $hasCf ? 'badge-active' : '' ?>"><?= $hasCf ? 'cf_clearance: Set' : 'cf_clearance: None' ?></span>
                    <span class="badge <?= $hasUa ? 'badge-info' : '' ?>"<?= $hasUa ? ' title="' . $e((string) $tok->user_agent) . '"' : '' ?>><?= $hasUa ? 'UA: Custom' : 'UA: Default' ?></span>
                    <?php if ($hasProxy): ?>
                      <span class="badge badge-info">Proxy: Custom</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td><span class="badge"><?= $e($tok->plan_type) ?></span></td>
                <td>
                  <?php if (count($orgs) > 1): ?>
                    <form method="post" action="<?= $e($adminUrl . '/tokens/' . $tok->id . '/org') ?>" class="inline-form">
                      <?= $csrf ?>
                      <label class="sr-only" for="tok_org_<?= $e($tok->id) ?>">Active Organization for token #<?= $e($tok->id) ?></label>
                      <select id="tok_org_<?= $e($tok->id) ?>" name="org_id" style="width:auto">
                        <?php foreach ($orgs as $org): ?>
                          <?php $uuid = (string) ($org['uuid'] ?? ''); ?>
                          <option value="<?= $e($uuid) ?>" <?= $tok->org_id === $uuid ? 'selected' : '' ?>>
                            <?= $e(($org['name'] ?? $uuid) . ' (' . substr($uuid, 0, 8) . ')') ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                      <button type="submit" class="btn">Switch</button>
                    </form>
                  <?php else: ?>
                    <code><?= $e($tok->org_id ?: 'pending') ?></code>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge <?= $tok->status === 'active' ? 'badge-active' : 'badge-cooldown' ?>"><?= $e($tok->status) ?></span>
                  <?php if ((int) $tok->consecutive_errors > 0): ?>
                    <span class="badge badge-error"><?= $e((int) $tok->consecutive_errors) ?> errors</span>
                  <?php endif; ?>
                  <?php if ($tok->cooldown_until && $tok->cooldown_until->isFuture()): ?>
                    <div class="sub-note">Until <?= $e($tok->cooldown_until->toIso8601String()) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($tok->last_error)): ?>
                    <div class="diag-note"><?= $e($tok->last_error) ?></div>
                  <?php endif; ?>
                </td>
                <td class="nowrap"><?= $e($tok->active_requests) ?> / <?= $e($tok->total_requests) ?></td>
                <td class="nowrap">
                  <button type="button" class="btn tok-edit-btn" aria-expanded="false" aria-controls="tok_edit_row_<?= $e($tok->id) ?>" data-tok-edit="<?= $e($tok->id) ?>">Edit</button>
                  <form method="post" action="<?= $e($adminUrl . '/tokens/' . $tok->id . '/test') ?>" class="inline-form">
                    <?= $csrf ?>
                    <button type="submit" class="btn">Test</button>
                  </form>
                  <form method="post" action="<?= $e($adminUrl . '/tokens/' . $tok->id) ?>" class="inline-form">
                    <?= $csrf ?>
                    <input type="hidden" name="_method" value="DELETE">
                    <button type="submit" class="btn btn-danger">Delete</button>
                  </form>
                </td>
              </tr>
              <tr id="tok_edit_row_<?= $e($tok->id) ?>" class="tok-edit-row" hidden>
                <td colspan="7">
                  <div class="tok-edit-panel">
                    <div class="tok-edit-head">
                      <strong>Edit Account #<?= $e($tok->id) ?> · User-Agent, <code>cf_clearance</code> &amp; Proxy</strong>
                      <div class="actions">
                        <button type="button" class="btn tok-fill-browser-ua" data-target="tok_edit_ua_<?= $e($tok->id) ?>">Use Current Browser UA</button>
                      </div>
                    </div>
                    <form method="post" action="<?= $e($adminUrl . '/tokens/' . $tok->id . '/update') ?>">
                      <?= $csrf ?>
                      <div class="fields-2">
                        <div>
                          <label for="tok_edit_name_<?= $e($tok->id) ?>">Account Label</label>
                          <input id="tok_edit_name_<?= $e($tok->id) ?>" type="text" name="name" autocomplete="off" value="<?= $e($tok->name ?: '') ?>">
                        </div>
                        <div>
                          <label for="tok_edit_ua_<?= $e($tok->id) ?>">User-Agent Override</label>
                          <input id="tok_edit_ua_<?= $e($tok->id) ?>" type="text" name="user_agent" autocomplete="off" value="<?= $e($tok->user_agent ?? '') ?>" placeholder="Leave blank for default UA (or click Use Current Browser UA)">
                        </div>
                      </div>
                      <div class="fields-2">
                        <div>
                          <label for="tok_edit_cf_<?= $e($tok->id) ?>">cf_clearance Cookie</label>
                          <input id="tok_edit_cf_<?= $e($tok->id) ?>" type="text" name="cf_clearance" autocomplete="off" value="" placeholder="<?= $hasCf ? 'Stored securely (leave blank to keep existing)' : 'Paste cf_clearance value if issued by Cloudflare' ?>">
                        </div>
                        <div>
                          <label for="tok_edit_proxy_<?= $e($tok->id) ?>">Account Proxy Override</label>
                          <input id="tok_edit_proxy_<?= $e($tok->id) ?>" type="text" name="proxy_url" autocomplete="off" value="" placeholder="<?= $hasProxy ? 'Stored securely (leave blank to keep existing)' : 'socks5://127.0.0.1:1080' ?>">
                        </div>
                      </div>
                      <?php if ($hasCf): ?>
                        <label class="check-row" for="tok_edit_clear_cf_<?= $e($tok->id) ?>"><input id="tok_edit_clear_cf_<?= $e($tok->id) ?>" type="checkbox" name="clear_cf_clearance" value="1"> Clear saved <code>cf_clearance</code> cookie</label>
                      <?php endif; ?>
                      <?php if ($hasProxy): ?>
                        <label class="check-row" for="tok_edit_clear_proxy_<?= $e($tok->id) ?>"><input id="tok_edit_clear_proxy_<?= $e($tok->id) ?>" type="checkbox" name="clear_proxy_url" value="1"> Clear saved account proxy override</label>
                      <?php endif; ?>
                      <label class="check-row" for="tok_edit_verify_<?= $e($tok->id) ?>"><input id="tok_edit_verify_<?= $e($tok->id) ?>" type="checkbox" name="verify_after_save" value="1"> Verify account against <code>/api/organizations</code> right after saving</label>
                      <div class="form-actions">
                        <button type="submit" class="btn btn-primary">Save Account Changes</button>
                        <button type="button" class="btn tok-edit-cancel" data-tok-edit="<?= $e($tok->id) ?>">Cancel</button>
                      </div>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="grid-2">
      <div class="card">
        <div class="card-head">
          <h2>Recent Tracked Conversations</h2>
          <a class="btn" href="<?= $e($navPaths['playground'] ?? '/claude-mirror/playground') ?>">Inspect in Playground</a>
        </div>
        <?php if ($conversations->isEmpty()): ?>
          <p class="sub">No gateway or Playground conversations recorded yet.</p>
        <?php else: ?>
          <div class="table-wrap">
          <table>
            <thead><tr><th>ID</th><th>Model</th><th>Title</th><th>Turns</th><th>Last Active</th></tr></thead>
            <tbody>
              <?php foreach ($conversations as $conv): ?>
                <tr>
                  <td class="nowrap"><code><?= $e($conv->conversation_id) ?></code></td>
                  <td class="nowrap"><?= $e($conv->model) ?></td>
                  <td><?= $e($conv->title ?: 'Untitled') ?></td>
                  <td class="nowrap"><?= $e($conv->request_count) ?></td>
                  <td class="nowrap"><?= $e($conv->last_active_at?->toIso8601String() ?? '') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          </div>
        <?php endif; ?>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>Sanitized Recent Failures</h2>
          <form method="post" action="<?= $e($adminUrl . '/failures/clear') ?>" class="inline-form">
            <?= $csrf ?>
            <button type="submit" class="btn">Clear</button>
          </form>
        </div>
        <?php if ($failures === []): ?>
          <p class="sub">No recent upstream or protocol errors recorded.</p>
        <?php else: ?>
          <div class="table-wrap">
          <table>
            <thead><tr><th>Time</th><th>Code</th><th>Category</th><th>Details</th></tr></thead>
            <tbody>
              <?php foreach ($failures as $row): ?>
                <tr>
                  <td class="nowrap"><?= $e($row['time'] ?? '') ?></td>
                  <td class="nowrap"><code><?= $e($row['code'] ?? '') ?></code></td>
                  <td class="nowrap"><?= $e($row['protocolCategory'] ?? '-') ?></td>
                  <td style="max-width:340px;word-break:break-word;overflow-wrap:anywhere;"><?= $e($row['summary'] ?? '') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <script>
  (function () {
    var form = document.getElementById('tok_form');
    var card = document.getElementById('tok_card');
    var dropzone = document.getElementById('tok_dropzone');
    var fileInput = document.getElementById('tok_session_file');
    var sessionInput = document.getElementById('tok_session_input');
    var nameInput = document.getElementById('tok_name');
    var cfInput = document.getElementById('tok_cf_clearance');
    var uaInput = document.getElementById('tok_user_agent');
    var autoSubmit = document.getElementById('tok_auto_submit');
    var statusBox = document.getElementById('tok_detect_status');

    var submitting = false;

    function decodeJwtName(rh) {
      if (typeof rh !== 'string') return '';
      var clean = rh.trim();
      if (clean.indexOf('sk-ant-rh-') === 0) clean = clean.slice(10);
      var parts = clean.split('.');
      if (parts.length < 2 || !parts[1]) return '';
      try {
        var b64 = parts[1].replace(/-/g, '+').replace(/_/g, '/');
        while (b64.length % 4) b64 += '=';
        var bin = atob(b64);
        var bytes = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
        var json = typeof TextDecoder === 'function' ? new TextDecoder().decode(bytes) : bin;
        var obj = JSON.parse(json);
        return (obj && typeof obj.name === 'string') ? obj.name.trim() : '';
      } catch (_e) {
        return '';
      }
    }

    function fromCookiePairs(pairs, format, ua) {
      var sk = pairs.sessionKey || pairs.sessionKeyV3 || '';
      if (!sk) return null;
      return {
        format: format,
        sessionKey: sk,
        cfClearance: pairs.cf_clearance || '',
        orgId: pairs.lastActiveOrg || '',
        name: decodeJwtName(pairs.routingHint || ''),
        userAgent: ua || ''
      };
    }

    function parseCookieChunk(chunk) {
      var pairs = {};
      var clean = String(chunk || '').replace(/^cookie:\s*/i, '');
      clean.split(';').forEach(function (part) {
        var idx = part.indexOf('=');
        if (idx <= 0) return;
        var k = part.slice(0, idx).trim();
        var v = part.slice(idx + 1).trim();
        if (k && v) pairs[k] = v;
      });
      return pairs;
    }

    function parsePreview(raw) {
      var s = String(raw || '').replace(/^\uFEFF/, '').trim();
      if (s.charAt(0) === '"' && s.charAt(s.length - 1) === '"') {
        try {
          var u = JSON.parse(s);
          if (typeof u === 'string') s = u.replace(/^\uFEFF/, '').trim();
        } catch (_e) {}
      }
      if (!s) return null;

      if (s.charAt(0) === '[' || s.charAt(0) === '{') {
        try {
          var parsed = JSON.parse(s);
          if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
            var dk = parsed.session_key || parsed.sessionKey || '';
            if (typeof dk === 'string' && dk.trim()) {
              return {
                format: 'JSON Config',
                sessionKey: dk.trim(),
                cfClearance: String(parsed.cf_clearance || '').trim(),
                orgId: String(parsed.org_id || parsed.lastActiveOrg || '').trim(),
                name: String(parsed.name || '').trim(),
                userAgent: String(parsed.user_agent || parsed.userAgent || '').trim()
              };
            }
          }
          var arr = Array.isArray(parsed) ? parsed : (parsed && Array.isArray(parsed.cookies) ? parsed.cookies : null);
          if (arr) {
            var pairs = {};
            for (var i = 0; i < arr.length; i++) {
              var item = arr[i];
              if (item && typeof item.name === 'string' && typeof item.value === 'string' && item.value.trim()) {
                pairs[item.name.trim()] = item.value.trim();
              }
            }
            var ua = (parsed && !Array.isArray(parsed)) ? String(parsed.user_agent || parsed.userAgent || '').trim() : '';
            var res = fromCookiePairs(pairs, 'Cookie JSON Export', ua);
            if (res) return res;
          }
        } catch (_e) {}
      }

      var uaMatch = s.match(/(?:-H|--header)\s+['"]user-agent\s*:\s*([^'"]+)['"]/i)
        || s.match(/(?:-A|--user-agent)\s+['"]([^'"]+)['"]/i)
        || s.match(/^[ \t]*user-agent\s*:\s*(.+)$/im);
      var foundUa = uaMatch ? uaMatch[1].trim() : '';

      var cookieChunks = [];
      var rx1 = /(?:-H|--header)\s+['"]cookie\s*:\s*([^'"]+)['"]/gi;
      var rx2 = /(?:-b|--cookie)\s+['"]([^'"]+)['"]/gi;
      var m;
      while ((m = rx1.exec(s)) !== null) cookieChunks.push(m[1]);
      while ((m = rx2.exec(s)) !== null) cookieChunks.push(m[1]);
      if (cookieChunks.length === 0) {
        var rx3 = /^[ \t]*cookie\s*:\s*(.+)$/gim;
        while ((m = rx3.exec(s)) !== null) cookieChunks.push(m[1]);
      }
      if (cookieChunks.length > 0) {
        var resCurl = fromCookiePairs(parseCookieChunk(cookieChunks.join('; ')), /^\s*curl\b/i.test(s) ? 'cURL Export' : 'HTTP Headers', foundUa);
        if (resCurl) return resCurl;
      }

      if (s.indexOf('\t') !== -1) {
        var np = {};
        s.split(/\r?\n/).forEach(function (line) {
          var t = line.trim();
          if (!t || t.charAt(0) === '#') return;
          var cols = t.split('\t');
          if (cols.length >= 7 && cols[5] && cols[6]) np[cols[5].trim()] = cols[6].trim();
        });
        var resNs = fromCookiePairs(np, 'Netscape cookies.txt', foundUa);
        if (resNs) return resNs;
      }

      if (s.indexOf('=') !== -1 || s.indexOf(';') !== -1) {
        var resCs = fromCookiePairs(parseCookieChunk(s), 'Cookie Header', '');
        if (resCs) return resCs;
      }

      var rawMatch = s.match(/^(sk-ant-sid\S+)$/i);
      if (rawMatch) {
        return { format: 'Raw sessionKey', sessionKey: rawMatch[1], cfClearance: '', orgId: '', name: '', userAgent: '' };
      }
      return null;
    }

    function applyParsed(info, shouldAutoSubmit, fileLabel) {
      if (!info) {
        if (statusBox) {
          statusBox.className = 'detect-box';
          statusBox.textContent = '';
        }
        return;
      }
      if (nameInput && !nameInput.value.trim() && info.name) nameInput.value = info.name;
      if (cfInput && !cfInput.value.trim() && info.cfClearance) cfInput.value = info.cfClearance;
      if (uaInput && !uaInput.value.trim() && info.userAgent) uaInput.value = info.userAgent;

      if (statusBox) {
        var masked = info.sessionKey.slice(0, 14) + '…';
        var parts = [(fileLabel ? fileLabel + ' · ' : '') + info.format, 'sessionKey ' + masked];
        if (info.orgId) parts.push('Org ' + info.orgId.slice(0, 8));
        if (info.name) parts.push('Label ' + info.name);
        if (info.cfClearance) parts.push('cf_clearance');
        if (info.userAgent) parts.push('User-Agent');
        statusBox.textContent = (shouldAutoSubmit && autoSubmit && autoSubmit.checked ? 'Auto-configuring: ' : 'Detected: ') + parts.join(' · ');
        statusBox.className = 'detect-box is-visible';
      }

      if (shouldAutoSubmit && autoSubmit && autoSubmit.checked && !submitting && form) {
        submitting = true;
        setTimeout(function () { form.submit(); }, 60);
      }
    }

    function loadFile(file) {
      if (!file) return;
      var reader = new FileReader();
      reader.onload = function () {
        var content = typeof reader.result === 'string' ? reader.result : '';
        sessionInput.value = content;
        applyParsed(parsePreview(content), true, file.name);
      };
      reader.readAsText(file);
    }

    if (form && sessionInput) {
      if (fileInput) {
        fileInput.addEventListener('change', function () {
          if (fileInput.files && fileInput.files[0]) loadFile(fileInput.files[0]);
        });
      }

      if (dropzone) {
        ['dragenter', 'dragover'].forEach(function (ev) {
          dropzone.addEventListener(ev, function (e) {
            e.preventDefault();
            dropzone.classList.add('is-dragover');
          });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
          dropzone.addEventListener(ev, function (e) {
            e.preventDefault();
            dropzone.classList.remove('is-dragover');
          });
        });
        dropzone.addEventListener('drop', function (e) {
          var files = e.dataTransfer && e.dataTransfer.files;
          if (files && files[0]) {
            if (fileInput) {
              try { fileInput.files = files; } catch (_e) {}
            }
            loadFile(files[0]);
          } else if (e.dataTransfer) {
            var txt = e.dataTransfer.getData('text/plain');
            if (txt) {
              sessionInput.value = txt;
              applyParsed(parsePreview(txt), true, '');
            }
          }
        });
      }

      if (card) {
        card.addEventListener('paste', function (e) {
          var cd = e.clipboardData;
          if (!cd) return;
          if (cd.files && cd.files.length > 0) {
            e.preventDefault();
            if (fileInput) {
              try { fileInput.files = cd.files; } catch (_e) {}
            }
            loadFile(cd.files[0]);
            return;
          }
          var pastedText = cd.getData('text/plain');
          if (pastedText && document.activeElement !== sessionInput) {
            var parsed = parsePreview(pastedText);
            if (parsed) {
              e.preventDefault();
              sessionInput.value = pastedText;
              applyParsed(parsed, true, '');
            }
          }
        });
      }

      sessionInput.addEventListener('paste', function () {
        setTimeout(function () {
          applyParsed(parsePreview(sessionInput.value), true, '');
        }, 0);
      });

      sessionInput.addEventListener('input', function () {
        applyParsed(parsePreview(sessionInput.value), false, '');
      });
    }

    var editToggles = document.querySelectorAll('.tok-edit-btn, .tok-edit-cancel');
    function setEditRowOpen(id, open) {
      var row = document.getElementById('tok_edit_row_' + id);
      if (!row) return;
      row.hidden = !open;
      var btn = document.querySelector('.tok-edit-btn[data-tok-edit="' + id + '"]');
      if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    editToggles.forEach(function (el) {
      el.addEventListener('click', function () {
        var id = el.getAttribute('data-tok-edit');
        if (!id) return;
        var row = document.getElementById('tok_edit_row_' + id);
        if (!row) return;
        var willOpen = el.classList.contains('tok-edit-cancel') ? false : row.hidden;
        setEditRowOpen(id, willOpen);
      });
    });

    document.querySelectorAll('.tok-fill-browser-ua').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var targetId = btn.getAttribute('data-target');
        var input = targetId ? document.getElementById(targetId) : null;
        if (input && typeof navigator !== 'undefined' && navigator.userAgent) {
          input.value = navigator.userAgent;
          input.focus();
        }
      });
    });

    var testRedisBtn = document.getElementById('btn_test_redis');
    var redisStatusEl = document.getElementById('redis_test_output');
    if (testRedisBtn && redisStatusEl) {
      testRedisBtn.addEventListener('click', async function () {
        testRedisBtn.disabled = true;
        redisStatusEl.className = 'redis-status is-visible';
        redisStatusEl.textContent = 'Testing Redis connection...';
        try {
          var csrfInput = document.querySelector('#runtime_settings_form input[name="_token"]');
          var payload = {
            redis_client: document.getElementById('set_redis_client')?.value || 'auto',
            redis_host: document.getElementById('set_redis_host')?.value || '',
            redis_port: document.getElementById('set_redis_port')?.value || '6379',
            redis_database: document.getElementById('set_redis_db')?.value || '0',
            redis_url: document.getElementById('set_redis_url')?.value || '',
            redis_password: document.getElementById('set_redis_password')?.value || ''
          };
          var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
          if (csrfInput && csrfInput.value) headers['X-CSRF-TOKEN'] = csrfInput.value;

          var res = await fetch(<?= json_encode($adminUrl . '/runtime/test-redis', JSON_UNESCAPED_SLASHES) ?>, {
            method: 'POST',
            headers: headers,
            credentials: 'same-origin',
            body: JSON.stringify(payload)
          });
          var data = await res.json();
          if (data.ok) {
            redisStatusEl.className = 'redis-status is-visible is-ok';
            redisStatusEl.textContent = 'Connected (' + data.client + '): ' + (data.ping || 'PONG') + ' in ' + data.latency_ms + ' ms';
          } else {
            redisStatusEl.className = 'redis-status is-visible is-err';
            redisStatusEl.textContent = 'Failed (' + (data.client || 'redis') + '): ' + (data.error || 'Unable to connect.');
          }
        } catch (err) {
          redisStatusEl.className = 'redis-status is-visible is-err';
          redisStatusEl.textContent = 'Redis test request failed: ' + (err && err.message ? err.message : String(err));
        } finally {
          testRedisBtn.disabled = false;
        }
      });
    }
  })();
  </script>
</body>
</html>
