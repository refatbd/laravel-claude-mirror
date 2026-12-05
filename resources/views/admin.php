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
$transportDriver = (string) ($config['transport']['driver'] ?? 'guzzle');
$sidecarUrl = (string) ($config['transport']['sidecar_url'] ?? 'http://127.0.0.1:8789');
$httpProxy = (string) ($config['http']['proxy'] ?? '');
$artifactsMode = (string) ($config['artifacts']['mode'] ?? 'subpath');
$ucDomain = (string) ($config['artifacts']['usercontent_domain'] ?? '');
$frameDomain = (string) ($config['artifacts']['frame_domain'] ?? '');
$allowedHosts = implode(', ', (array) ($config['allowed_hosts'] ?? []));
$redisEnabled = (string) ($config['redis']['enabled'] ?? 'auto');
$blockTelemetry = (bool) ($config['browser']['block_telemetry'] ?? true);
$cooldownSeconds = (int) ($config['pool']['cooldown_seconds'] ?? 60);
$maxConcurrent = (int) ($config['pool']['max_concurrent_per_token'] ?? 5);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Claude Mirror Control Panel</title>
  <style>
    :root { --bg: #f8fafc; --card: #ffffff; --border: #e2e8f0; --text: #0f172a; --muted: #64748b; --accent: #c2410c; }
    * { box-sizing: border-box; }
    body { font-family: ui-sans-serif, system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 24px; line-height: 1.45; }
    .wrap { max-width: 1080px; margin: 0 auto; display: grid; gap: 18px; }
    header { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; }
    h1 { font-size: 20px; margin: 0; }
    .sub { color: var(--muted); font-size: 13px; margin-top: 2px; }
    .actions { display: flex; gap: 8px; align-items: center; }
    .btn { display: inline-block; padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--card); color: var(--text); text-decoration: none; font-size: 13px; font-weight: 600; cursor: pointer; }
    .btn-primary { background: #0f172a; color: #fff; border-color: #0f172a; }
    .btn-danger { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 18px; }
    .card h2 { font-size: 15px; margin: 0 0 12px; }
    .grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
    .stat { padding: 12px; border: 1px solid var(--border); border-radius: 10px; background: #fcfcfd; }
    .stat .k { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
    .stat .v { font-size: 18px; font-weight: 700; margin-top: 4px; }
    .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px; }
    label { display: block; font-size: 12px; font-weight: 600; color: #334155; margin: 10px 0 4px; }
    input, textarea, select { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; font-family: inherit; background: #fff; }
    textarea { min-height: 76px; font-family: ui-monospace, SFMono-Regular, monospace; font-size: 12px; }
    .banner { padding: 11px 14px; border-radius: 10px; font-size: 13px; border: 1px solid; }
    .banner-success { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
    .banner-error { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
    .banner-warn { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid var(--border); vertical-align: middle; }
    th { font-size: 11px; text-transform: uppercase; color: var(--muted); }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; background: #f1f5f9; }
    .badge-active { background: #dcfce7; color: #166534; }
    .badge-cooldown { background: #fef3c7; color: #92400e; }
    .badge-error { background: #fee2e2; color: #991b1b; margin-left: 4px; }
    .inline-form { display: inline-flex; gap: 6px; align-items: center; }
    .check-row { display: flex; align-items: center; gap: 8px; margin-top: 10px; font-size: 12px; }
    .check-row input { width: auto; }
    .fields-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; }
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
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div>
        <h1>Claude Mirror Control Panel</h1>
        <div class="sub">Official Claude.ai web reverse proxy &amp; encrypted sessionKey pool</div>
      </div>
      <div class="actions">
        <a class="btn" href="/" target="_blank">Open Claude UI</a>
        <a class="btn" href="<?= $e($healthUrl) ?>" target="_blank">Health JSON</a>
        <?php if ($hasAdminAuth): ?>
          <form method="post" action="<?= $e($adminUrl . '/logout') ?>" class="inline-form">
            <?= $csrf ?>
            <button type="submit" class="btn">Logout</button>
          </form>
        <?php endif; ?>
      </div>
    </header>

    <?php if (!$hasAdminAuth): ?>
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
      <div class="stat"><div class="k">Transport</div><div class="v"><?= $e($transportDriver) ?></div></div>
      <div class="stat"><div class="k">Artifacts Mode</div><div class="v"><?= $e($artifactsMode) ?></div></div>
      <div class="stat"><div class="k">Redis Cache</div><div class="v"><?= $redisActive ? 'Active' : 'Fallback' ?></div></div>
    </div>

    <div class="grid-2">
      <div class="card" id="tok_card">
        <h2>Add / Update Claude Session</h2>
        <form id="tok_form" method="post" action="<?= $e($adminUrl . '/tokens') ?>" enctype="multipart/form-data">
          <?= $csrf ?>
          <div id="tok_dropzone" class="dropzone">
            <div class="dropzone-row">
              <div>
                <div style="font-size:12px;font-weight:600;color:#334155;">Quick Import (<code>calude.txt</code> / Cookie JSON / cURL / Header)</div>
                <div class="sub-note">Drop a file, choose file, or press <code>Ctrl+V</code> to paste a file or full export text</div>
              </div>
              <label for="tok_session_file" class="btn" style="margin:0;width:auto;">Choose File</label>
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

          <label for="tok_user_agent">Optional User-Agent Override (must match cf_clearance browser)</label>
          <input id="tok_user_agent" type="text" name="user_agent" autocomplete="off" placeholder="Auto-detected from cURL/headers or leave default">

          <label for="tok_proxy_url">Optional Per-Account Proxy URL</label>
          <input id="tok_proxy_url" type="text" name="proxy_url" autocomplete="off" placeholder="socks5://127.0.0.1:1080 or http://...">

          <label class="check-row" for="tok_auto_submit"><input id="tok_auto_submit" type="checkbox" checked> Auto-verify &amp; configure immediately on file drop / paste</label>
          <label class="check-row" for="tok_skip_verify"><input id="tok_skip_verify" type="checkbox" name="skip_verify" value="1"> Skip live /api/organizations check on save</label>
          <div style="margin-top: 12px;"><button type="submit" class="btn btn-primary">Verify &amp; Save Session</button></div>
        </form>
      </div>

      <div class="card">
        <h2>Runtime Transport &amp; Domain Settings</h2>
        <form method="post" action="<?= $e($adminUrl . '/settings') ?>">
          <?= $csrf ?>
          <label for="set_transport_driver">HTTP/TLS Transport Driver</label>
          <select id="set_transport_driver" name="transport_driver">
            <option value="guzzle" <?= $transportDriver === 'guzzle' ? 'selected' : '' ?>>guzzle (Direct PHP / Proxy)</option>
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

          <label for="set_usercontent_domain">Subdomain Mode: UserContent Domain</label>
          <input id="set_usercontent_domain" type="text" name="usercontent_domain" autocomplete="off" value="<?= $e($ucDomain) ?>" placeholder="claudeusercontent.example.com">

          <label for="set_frame_domain">Subdomain Mode: Frame Base Domain</label>
          <input id="set_frame_domain" type="text" name="frame_domain" autocomplete="off" value="<?= $e($frameDomain) ?>" placeholder="frame.example.com">

          <label for="set_allowed_hosts">Allowed Hostnames (comma-separated, blank = allow all)</label>
          <input id="set_allowed_hosts" type="text" name="allowed_hosts" autocomplete="off" value="<?= $e($allowedHosts) ?>" placeholder="claude.example.com, 127.0.0.1">

          <div class="fields-2">
            <div>
              <label for="set_redis_enabled">Redis Mode</label>
              <select id="set_redis_enabled" name="redis_enabled">
                <option value="auto" <?= $redisEnabled === 'auto' ? 'selected' : '' ?>>auto</option>
                <option value="enabled" <?= $redisEnabled === 'enabled' ? 'selected' : '' ?>>enabled</option>
                <option value="disabled" <?= $redisEnabled === 'disabled' ? 'selected' : '' ?>>disabled</option>
              </select>
            </div>
            <div>
              <label for="set_cooldown_seconds">Token Cooldown (sec)</label>
              <input id="set_cooldown_seconds" type="number" name="cooldown_seconds" min="5" max="86400" value="<?= $e($cooldownSeconds) ?>">
            </div>
            <div>
              <label for="set_max_concurrent">Max Concurrent / Token</label>
              <input id="set_max_concurrent" type="number" name="max_concurrent_per_token" min="1" max="100" value="<?= $e($maxConcurrent) ?>">
            </div>
          </div>

          <input type="hidden" name="block_telemetry" value="0">
          <label class="check-row" for="set_block_telemetry">
            <input id="set_block_telemetry" type="checkbox" name="block_telemetry" value="1" <?= $blockTelemetry ? 'checked' : '' ?>>
            Block Claude.ai telemetry &amp; RUM beacons (recommended)
          </label>

          <div style="margin-top: 12px;"><button type="submit" class="btn btn-primary">Save Settings</button></div>
        </form>
      </div>
    </div>

    <div class="card">
      <h2>Configured Claude Accounts</h2>
      <?php if ($tokens->isEmpty()): ?>
        <p class="sub">No Claude sessions stored yet.</p>
      <?php else: ?>
        <div class="table-wrap">
        <table>
          <thead><tr><th>ID</th><th>Name</th><th>Plan</th><th>Active Org</th><th>Status</th><th>Requests</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach ($tokens as $tok): ?>
              <?php $orgs = (array) ($tok->account_meta['organizations'] ?? []); ?>
              <tr>
                <td>#<?= $e($tok->id) ?></td>
                <td><?= $e($tok->name ?: 'Claude Account') ?></td>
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
                <td><?= $e($tok->total_requests) ?></td>
                <td class="nowrap">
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
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
        <h2 style="margin:0">Sanitized Recent Failures</h2>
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
                <td style="word-break:break-word;"><?= $e($row['summary'] ?? '') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php endif; ?>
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
    if (!form || !sessionInput) return;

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

      if (shouldAutoSubmit && autoSubmit && autoSubmit.checked && !submitting) {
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
  })();
  </script>
</body>
</html>
