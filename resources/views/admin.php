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
    .inline-form { display: inline-flex; gap: 6px; align-items: center; }
    .check-row { display: flex; align-items: center; gap: 8px; margin-top: 10px; font-size: 12px; }
    .check-row input { width: auto; }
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
      <div class="card">
        <h2>Add / Update Claude Session</h2>
        <form method="post" action="<?= $e($adminUrl . '/tokens') ?>">
          <?= $csrf ?>
          <label>Account Label</label>
          <input type="text" name="name" placeholder="Personal Claude Pro">

          <label>sessionKey, Cookie Header, or Cookie JSON Export</label>
          <textarea name="session_input" placeholder="sk-ant-sid01-... OR Cookie: sessionKey=...; cf_clearance=..." required></textarea>

          <label>Optional cf_clearance Cookie</label>
          <input type="text" name="cf_clearance" placeholder="Leave blank if auto-parsed or not required">

          <label>Optional User-Agent Override (must match cf_clearance browser)</label>
          <input type="text" name="user_agent" placeholder="Mozilla/5.0 ...">

          <label>Optional Per-Account Proxy URL</label>
          <input type="text" name="proxy_url" placeholder="socks5://127.0.0.1:1080 or http://...">

          <label class="check-row"><input type="checkbox" name="skip_verify" value="1"> Skip live /api/organizations check on save</label>
          <div style="margin-top: 12px;"><button type="submit" class="btn btn-primary">Verify &amp; Save Session</button></div>
        </form>
      </div>

      <div class="card">
        <h2>Runtime Transport &amp; Domain Settings</h2>
        <form method="post" action="<?= $e($adminUrl . '/settings') ?>">
          <?= $csrf ?>
          <label>HTTP/TLS Transport Driver</label>
          <select name="transport_driver">
            <option value="guzzle" <?= $transportDriver === 'guzzle' ? 'selected' : '' ?>>guzzle (Direct PHP / Proxy)</option>
            <option value="sidecar" <?= $transportDriver === 'sidecar' ? 'selected' : '' ?>>sidecar (Python curl_cffi Chrome TLS Relay)</option>
          </select>

          <label>Sidecar Relay URL</label>
          <input type="text" name="sidecar_url" value="<?= $e($sidecarUrl) ?>">

          <label>Global Upstream Proxy (HTTP / SOCKS5 / WARP)</label>
          <input type="text" name="http_proxy" value="<?= $e($httpProxy) ?>" placeholder="socks5://127.0.0.1:40000">

          <label>Artifacts Mode</label>
          <select name="artifacts_mode">
            <option value="subpath" <?= $artifactsMode === 'subpath' ? 'selected' : '' ?>>subpath (Single-domain / Localhost)</option>
            <option value="subdomain" <?= $artifactsMode === 'subdomain' ? 'selected' : '' ?>>subdomain (Dedicated usercontent + *.frame domains)</option>
          </select>

          <label>Subdomain Mode: UserContent Domain</label>
          <input type="text" name="usercontent_domain" value="<?= $e($ucDomain) ?>" placeholder="claudeusercontent.example.com">

          <label>Subdomain Mode: Frame Base Domain</label>
          <input type="text" name="frame_domain" value="<?= $e($frameDomain) ?>" placeholder="frame.example.com">

          <label>Allowed Hostnames (comma-separated, blank = allow all)</label>
          <input type="text" name="allowed_hosts" value="<?= $e($allowedHosts) ?>" placeholder="claude.example.com, 127.0.0.1">

          <label>Redis Mode</label>
          <select name="redis_enabled">
            <option value="auto" <?= $redisEnabled === 'auto' ? 'selected' : '' ?>>auto</option>
            <option value="enabled" <?= $redisEnabled === 'enabled' ? 'selected' : '' ?>>enabled</option>
            <option value="disabled" <?= $redisEnabled === 'disabled' ? 'selected' : '' ?>>disabled</option>
          </select>

          <div style="margin-top: 12px;"><button type="submit" class="btn btn-primary">Save Settings</button></div>
        </form>
      </div>
    </div>

    <div class="card">
      <h2>Configured Claude Accounts</h2>
      <?php if ($tokens->isEmpty()): ?>
        <p class="sub">No Claude sessions stored yet.</p>
      <?php else: ?>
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
                      <select name="org_id" style="width:auto">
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
                <td><span class="badge <?= $tok->status === 'active' ? 'badge-active' : 'badge-cooldown' ?>"><?= $e($tok->status) ?></span></td>
                <td><?= $e($tok->total_requests) ?></td>
                <td>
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
        <table>
          <thead><tr><th>Time</th><th>Code</th><th>Category</th><th>Details</th></tr></thead>
          <tbody>
            <?php foreach ($failures as $row): ?>
              <tr>
                <td><?= $e($row['time'] ?? '') ?></td>
                <td><code><?= $e($row['code'] ?? '') ?></code></td>
                <td><?= $e($row['protocolCategory'] ?? '-') ?></td>
                <td><?= $e($row['summary'] ?? '') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>
</body>
</html>
