<?php
/**
 * Shared 5-menu top navigation bar across Admin, Playground, API Docs, and Help pages.
 * Expects: $activeMenu ('admin'|'playground'|'docs'|'help'), $navPaths (array), $navBadge (string), $extraRightHtml (optional string).
 */
$eNav = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$activeMenu = $activeMenu ?? 'admin';
$navBadge = $navBadge ?? 'Claude Web + Gateway';
$extraRightHtml = $extraRightHtml ?? '';
$homeUrl = $navPaths['home'] ?? '/';
$playgroundUrl = $navPaths['playground'] ?? '/claude-mirror/playground';
$docsUrl = $navPaths['api_docs'] ?? '/claude-mirror/api-docs';
$adminUrl = $navPaths['admin'] ?? '/claude-mirror/admin';
$helpUrl = $navPaths['help'] ?? '/claude-mirror/help';
?>
<style>
  .cm-nav { background:#ffffff; border-bottom:1px solid #e2e8f0; padding:0 24px; min-height:58px; display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; font-family:ui-sans-serif,system-ui,-apple-system,sans-serif; }
  .cm-nav-brand { display:flex; align-items:center; gap:10px; font-weight:700; font-size:15px; color:#0f172a; text-decoration:none; }
  .cm-nav-pill { font-size:11px; font-weight:600; color:#9a3412; background:#ffedd5; border:1px solid #fed7aa; padding:2px 9px; border-radius:999px; white-space:nowrap; }
  .cm-nav-right { display:flex; align-items:center; gap:16px; flex-wrap:wrap; }
  .cm-nav-links { display:flex; align-items:center; gap:18px; flex-wrap:wrap; font-size:13px; }
  .cm-nav-links a { color:#475569; text-decoration:none; font-weight:600; padding:7px 2px; border-bottom:2px solid transparent; transition:color .15s, border-color .15s; white-space:nowrap; }
  .cm-nav-links a:hover { color:#0f172a; }
  .cm-nav-links a.is-active { color:#c2410c; border-bottom-color:#c2410c; }
  @media (max-width: 720px) {
    .cm-nav { padding:10px 14px; }
    .cm-nav-links { gap:12px; }
  }
</style>
<nav class="cm-nav" aria-label="Claude Mirror Navigation">
  <a class="cm-nav-brand" href="<?= $eNav($adminUrl) ?>">
    <span>Laravel Claude Mirror</span>
    <span class="cm-nav-pill"><?= $eNav($navBadge) ?></span>
  </a>
  <div class="cm-nav-right">
    <div class="cm-nav-links">
      <a href="<?= $eNav($homeUrl) ?>">Claude Web</a>
      <a href="<?= $eNav($playgroundUrl) ?>" class="<?= $activeMenu === 'playground' ? 'is-active' : '' ?>">Playground</a>
      <a href="<?= $eNav($docsUrl) ?>" class="<?= $activeMenu === 'docs' ? 'is-active' : '' ?>">API Docs</a>
      <a href="<?= $eNav($adminUrl) ?>" class="<?= $activeMenu === 'admin' ? 'is-active' : '' ?>">Settings &amp; Admin Dashboard</a>
      <a href="<?= $eNav($helpUrl) ?>" class="<?= $activeMenu === 'help' ? 'is-active' : '' ?>">Help &amp; About</a>
    </div>
    <?= $extraRightHtml ?>
  </div>
</nav>
