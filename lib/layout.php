<?php
/** Responsive app shell: sidebar (desktop) + top bar & bottom nav (mobile). */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';

/**
 * Item colour: one accent per item — its chosen colour (Item edit), else a fixed palette by id, so it never
 * changes between screens or sessions. Accent only (bars, rings, dots) — never text on white.
 */
// Soft, distinct hues that stay clear of the brand red (a red item would read as "Low").
function item_palette(): array { return ['#4F86B8','#E09A3E','#7C68B5','#3E9A72','#3FA3A6','#B5835A','#8C9A3E']; }
// Chosen colours from items.color; empty if the column is missing.
function item_colors(): array {
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach (db()->query('SELECT id, color FROM items WHERE color IS NOT NULL') as $r) {
                if (preg_match('/^#[0-9a-f]{6}$/i', (string)$r['color'])) $map[(int)$r['id']] = $r['color'];
            }
        } catch (Throwable $e) { $map = []; }
    }
    return $map;
}
function item_color(int $id): string {
    $set = item_colors();
    if (isset($set[$id])) return $set[$id];
    $p = item_palette();
    return $p[(max(1, $id) - 1) % count($p)];
}
function item_style(int $id): string {
    return ' style="--sc:' . item_color($id) . '"';
}

// Stored notes keep their old wording ("Pack (Single)", "Order #12 (Pack)"); show them plainly.
function note_label(?string $note): string {
    return trim((string)preg_replace(['/^Pack \((Single|Group)\)/', '/^(Order #\d+) \(Pack\)/'], ['$1', '$1'], (string)$note));
}

/** One letter for an avatar circle. UTF-8 safe; skips Thai/Lao leading vowels
 *  (เ แ โ ใ ไ) and combining marks, so "แพร" gives "พ" and "Sam" gives "S". */
function name_initial(?string $name): string {
    preg_match_all('/./su', (string)$name, $m);
    $fallback = '';
    foreach ($m[0] as $c) {
        if (preg_match('/^[\s\p{M}\p{C}]$/u', $c)) continue;
        if (preg_match('/^[\x{0E40}-\x{0E44}\x{0EC0}-\x{0EC4}]$/u', $c)) continue;
        if (preg_match('/^[\p{L}\p{N}]$/u', $c)) return mb_strtoupper($c, 'UTF-8');
        if ($fallback === '') $fallback = $c;
    }
    return $fallback;
}

function brand_logo(): string {
    // The compact PackDee wordmark (24px top bar, 28px sidebar). The shop's own name stays in the page title.
    return '<img src="' . e(base_url('assets/logo-compact.svg')) . '" alt="PackDee" width="123" height="24">';
}

/**
 * Full nav for the desktop sidebar / menu page. Keys identify the active tab.
 * [key, label, icon markup, url, adminOnly, group]. Grouped by when you use them:
 * Group ids (shown via t('nav.grp.<id>')): daily is the packing table, lookup answers
 * "what happened", manage is the shop.
 * Stock audit is linked from Inventory rather than the menu.
 */
function nav_links(array $u): array {
    $links = [
        ['home',     t('nav.home'),          icon('home'), base_url('index.php'),          false, ''],
        ['pack',     t('nav.pack'),          icon('pack'), base_url('pack.php'),           false, 'daily'],
        ['refill',   t('nav.refill'),  icon('move'), base_url('refill.php'),         false, 'daily'],
        ['count',    t('nav.count'),         icon('count'), base_url('count.php'),          false, 'daily'],
        ['check',    t('nav.check'),         icon('check'), base_url('check.php'),          false, 'lookup'],
        ['orders',   t('nav.orders'),        icon('orders'), base_url('orders.php'),         false, 'lookup'],
        ['history',  t('nav.history'),       icon('history'), base_url('admin/history.php'),  false, 'lookup'],
        ['items',    t('nav.items'),     icon('inventory'), base_url('admin/index.php'),    true,  'manage'],
        ['analytics',t('nav.analytics'),     icon('chart'), base_url('analytics.php'),       true,  'manage'],
        ['users',    t('nav.users'),         icon('users'), base_url('admin/users.php'),    true,  'manage'],
        ['settings', t('nav.settings'),      icon('settings'), base_url('admin/settings.php'), true,  'manage'],
    ];
    return array_values(array_filter($links, fn($l) => !$l[4] || $u['role'] === 'admin'));
}

/**
 * Page shell.
 * $back — URL of this page's parent, or null for a top-level tab. Deliberately an
 * explicit URL rather than history.back(): installed to the home screen the app
 * cold-starts with empty history, and a deep link would strand the user.
 */
function header_html(string $title, string $active = '', ?string $back = null, array $opts = []): void {
    // $opts['i18n'] — key prefixes (e.g. 'js.pack.') the page's scripts read through QP.t().
    // $opts['body_class'] lets a full-screen tool (Pack) drop the top bar and size
    // itself to exactly one screen — see .pk-page in app.css.
    $bodyClass = trim((string)($opts['body_class'] ?? ''));
    $cfg = config();
    $pageLang = current_lang();   // before any output: a down database must not cut the page mid-tag
    $u = current_user();
    $links = $u ? nav_links($u) : [];
    ?><!doctype html>
<html lang="<?= e($pageLang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="<?= preg_match('/\b(pk|ck|cn)-page\b/', $bodyClass) ? '#111215' : '#FFFFFF' ?>">
<title><?= e($title) ?> · <?= e($cfg['app_name']) ?></title>
<link rel="manifest" href="<?= e(base_url('manifest.php')) ?>">
<?php // iOS ignores the manifest's icons and name — these are what it actually reads. ?>
<link rel="icon" href="<?= e(base_url('favicon.ico')) ?>" sizes="any">
<link rel="icon" href="<?= e(base_url('assets/favicon.svg')) ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="<?= e(base_url('assets/icons/apple-touch-icon.png')) ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="<?= e($cfg['app_name']) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/app.css')) ?>">
<?php // Deliberately blocking, in the head: the per-page scripts at the end of <body>
      // are not deferred, so anything deferred here would run AFTER them and QP.*
      // would be undefined when they initialise. The file is ~4KB. ?>
<script>window.QP_I18N=<?= i18n_js_json((array)($opts['i18n'] ?? [])) ?>;</script>
<script src="<?= e(asset_url('assets/app.js')) ?>"></script>
</head>
<body data-base="<?= e(base_url('')) ?>"<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?>>
<?= icon_sprite() ?>
<?php if (!$u): // login etc. — no chrome ?>
<div class="bare"><?php return; endif; ?>
<div class="app">

  <aside class="sidebar">
    <a class="logo" href="<?= e(base_url('index.php')) ?>"><?= brand_logo() ?></a>
    <nav>
      <?php $grp = null; foreach ($links as $l): ?>
        <?php if (($l[5] ?? '') !== '' && $l[5] !== $grp): $grp = $l[5]; ?><span class="nav-grp"><?= te('nav.grp.' . $grp) ?></span><?php endif; ?>
        <a class="<?= $active === $l[0] ? 'active' : '' ?>" href="<?= e($l[3]) ?>"><span class="ic"><?= $l[2] ?></span><?= e($l[1]) ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="foot"><b><?= e($u['name']) ?></b><?= $u['role']==='admin' ? ' · ' . te('role.admin') : '' ?><br>
      <a href="<?= e(base_url('logout.php')) ?>"><?= te('nav.logout') ?></a>
      <span class="ver"><a href="<?= e(base_url('changelog.php')) ?>">PackDee v<?= e(defined('APP_VERSION') ? APP_VERSION : '?') ?> · <?= te('nav.by') ?></a></span>
    </div>
  </aside>

  <div class="main">
    <header class="topbar<?= $back !== null ? ' has-back' : '' ?>">
      <?php if ($back !== null): ?>
        <a class="back" href="<?= e($back) ?>" aria-label="<?= te('nav.back') ?>"><?= icon('back') ?></a>
        <span class="ptitle"><?= e($title) ?></span>
      <?php else: ?>
        <a class="logo" href="<?= e(base_url('index.php')) ?>"><?= brand_logo() ?></a>
      <?php endif; ?>
      <?php if (!empty($opts['action'])): // a page's one top-right action (raw HTML, built by the page) ?>
        <span class="tb-act"><?= $opts['action'] ?></span>
      <?php else: ?>
        <span class="who"><?= e($u['name']) ?></span>
      <?php endif; ?>
    </header>
    <main class="wrap"><?php
}

function footer_html(string $active = ''): void {
    $u = current_user();
    if (!$u) { ?></div></body></html><?php return; }
    ?></main>
  </div><!-- /.main -->

  <!-- Same bottom nav for everyone; admin-only screens live in the Menu. -->
  <nav class="bottomnav">
    <a class="<?= $active==='home'?'active':'' ?>" href="<?= e(base_url('index.php')) ?>"><span class="ic"><?= icon('home') ?></span><?= te('nav.home') ?></a>
    <a class="<?= $active==='check'?'active':'' ?>" href="<?= e(base_url('check.php')) ?>"><span class="ic"><?= icon('check') ?></span><?= te('nav.check') ?></a>
    <a class="center <?= $active==='pack'?'active':'' ?>" href="<?= e(base_url('pack.php')) ?>"><span class="ic"><?= icon('pack') ?></span><?= te('nav.pack') ?></a>
    <a class="<?= $active==='history'?'active':'' ?>" href="<?= e(base_url('admin/history.php')) ?>"><span class="ic"><?= icon('history') ?></span><?= te('nav.history') ?></a>
    <a class="<?= $active==='menu'?'active':'' ?>" href="<?= e(base_url('menu.php')) ?>"><span class="ic"><?= icon('menu') ?></span><?= te('nav.menu') ?></a>
  </nav>

</div><!-- /.app -->
</body>
</html><?php
}
