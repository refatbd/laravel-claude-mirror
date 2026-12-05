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
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Claude Mirror Admin Login</title>
  <style>
    body { font-family: ui-sans-serif, system-ui, -apple-system, sans-serif; background: #f8fafc; color: #0f172a; margin: 0; display: grid; place-items: center; min-height: 100vh; }
    .card { width: 100%; max-width: 380px; background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 24px; box-shadow: 0 8px 30px rgba(15,23,42,.06); }
    h1 { font-size: 18px; margin: 0 0 8px; }
    p { font-size: 13px; color: #64748b; margin: 0 0 18px; }
    label { display: block; font-size: 12px; font-weight: 600; margin-bottom: 6px; color: #334155; }
    input[type=password] { width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; margin-bottom: 14px; }
    button { width: 100%; background: #0f172a; color: #fff; border: 0; padding: 10px 14px; border-radius: 8px; font-weight: 600; cursor: pointer; }
    button:hover { background: #1e293b; }
  </style>
</head>
<body>
  <div class="card">
    <h1>Claude Mirror Control Panel</h1>
    <p>Enter your configured Admin Key to manage Claude session tokens and runtime settings.</p>
    <form method="post" action="<?= $e($adminUrl . '/login') ?>">
      <?= $csrf ?>
      <label for="admin_key">Admin Key</label>
      <input id="admin_key" type="password" name="admin_key" autocomplete="current-password" required autofocus>
      <button type="submit">Sign in</button>
    </form>
  </div>
</body>
</html>
