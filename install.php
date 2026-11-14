<?php
/**
 * PackDee setup wizard.
 *
 * Open http://localhost/packdee/install.php in a browser. Three steps:
 *   1. check this PHP can run the app,
 *   2. connect to MySQL / MariaDB and create the database,
 *   3. name the shop and create the first admin (optionally with demo data),
 * then it writes config.php, builds the tables and hands over to the login page.
 *
 * It refuses to run once config.php says 'installed' => true, so leaving the file
 * in place is safe. Works before config.php exists: it never calls config()/db().
 */

// Lets lib/db.php know it is being loaded by the installer (no config.php yet).
const PACKDEE_INSTALLER = true;

require_once __DIR__ . '/lib/db.php';          // APP_VERSION + the app's timezone only
require_once __DIR__ . '/lib/migrations.php';
require_once __DIR__ . '/lib/demo.php';

const SS_MIN_PHP = '8.0.0';
$CONFIG_FILE = __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) session_start();
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function ss_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function ss_csrf(): string {
    if (empty($_SESSION['ss_csrf'])) $_SESSION['ss_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['ss_csrf'];
}
function ss_csrf_ok(): bool {
    $t = $_POST['csrf'] ?? '';
    return is_string($t) && $t !== '' && hash_equals($_SESSION['ss_csrf'] ?? '', $t);
}
function ss_redirect(string $step): void {
    header('Location: install.php?step=' . rawurlencode($step), true, 303);
    exit;
}

/** The current config.php as an array, or null if there isn't one. */
function ss_existing_config(string $file): ?array {
    if (!is_file($file)) return null;
    try { $c = include $file; } catch (Throwable $e) { return []; }
    return is_array($c) ? $c : [];
}

/** What this server needs. Each row: [label, ok, required, hint]. */
function ss_requirements(): array {
    $win = PHP_OS_FAMILY === 'Windows';
    $ini = php_ini_loaded_file() ?: 'php.ini';
    $iniHint = $win
        ? 'XAMPP Control Panel → Apache “Config” → PHP (php.ini). Find the line %s, delete the ; at its start, save, then Stop and Start Apache.'
        : 'Open ' . $ini . ', find the line %s, delete the ; at its start, save, then restart Apache.';
    $up  = __DIR__ . '/uploads';
    if (!is_dir($up)) @mkdir($up, 0755, true);
    $permHint = fn(string $path) => $win
        ? 'Right-click the folder ' . $path . ' → Properties → Security → Edit → Users → tick “Modify”.'
        : 'In Terminal run: chmod -R a+w "' . $path . '"';

    return [
        ['PHP ' . SS_MIN_PHP . ' or newer (you have ' . PHP_VERSION . ')',
            version_compare(PHP_VERSION, SS_MIN_PHP, '>='), true,
            'Install a current XAMPP (it ships PHP 8) from apachefriends.org.'],
        ['PDO MySQL driver (pdo_mysql)', extension_loaded('pdo_mysql'), true, sprintf($iniHint, 'extension=pdo_mysql')],
        ['Multibyte strings (mbstring)', extension_loaded('mbstring'), true, sprintf($iniHint, 'extension=mbstring')],
        ['Sessions', function_exists('session_start'), true, 'Your PHP build has sessions disabled. Reinstall XAMPP.'],
        ['The uploads folder is writable (item and label photos)', is_dir($up) && is_writable($up), false, $permHint($up)],
        ['The app folder is writable (to save config.php)', is_writable(__DIR__), false,
            $permHint(__DIR__) . ' Or skip it: you will get the file to save by hand.'],
    ];
}

/** Connect to the server (optionally a database). Throws PDOException. */
function ss_connect(array $db, bool $withName): PDO {
    $dsn = 'mysql:host=' . $db['host'] . ';port=' . (int)$db['port'] . ($withName ? ';dbname=' . $db['name'] : '') . ';charset=utf8mb4';
    return new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
}

/** A MySQL error, said so a beginner knows what to do next. */
function ss_db_error(PDOException $e, array $db): string {
    $msg  = $e->getMessage();
    $code = preg_match('/\[(\d{4})\]/', $msg, $m) ? (int)$m[1] : (int)($e->errorInfo[1] ?? 0);
    $where = $db['host'] . ':' . (int)$db['port'];
    switch ($code) {
        case 1045: return 'MySQL turned down that username or password. On a fresh XAMPP the user is root with an empty password (MAMP: root / root).';
        case 2002:
        case 2003:
        case 2006: return 'Can’t reach MySQL at ' . $where . '. Start MySQL in the XAMPP Control Panel (it turns green), then try again. MAMP uses port 8889.';
        case 2005: return 'Unknown server “' . $db['host'] . '”. On your own computer use localhost.';
        case 1044:
        case 1227: return 'User “' . $db['user'] . '” isn’t allowed to create the database “' . $db['name'] . '”. Create it in phpMyAdmin first, or use root.';
        case 1049: return 'Database “' . $db['name'] . '” doesn’t exist and couldn’t be created.';
    }
    return 'MySQL said: ' . preg_replace('/^SQLSTATE\[[^\]]*\]\s*(\[\d+\]\s*)?/', '', $msg);
}

/** Does this database already hold an install (users or items)? */
function ss_db_in_use(PDO $pdo): bool {
    foreach (['users', 'items'] as $t) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $q->execute([$t]);
        if ((int)$q->fetchColumn() && (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() > 0) return true;
    }
    return false;
}

/** config.php contents. $passPlaceholder leaves the password for the user to type in. */
function ss_config_php(array $db, string $appName, bool $passPlaceholder = false, string $tz = 'Asia/Bangkok'): string {
    $v = fn($x) => var_export($x, true);
    $pass = $passPlaceholder ? "''," . str_repeat(' ', 3) . "// ← type your MySQL password between the quotes" : $v($db['pass']) . ',';
    return "<?php\n"
         . "/**\n"
         . " * PackDee settings — written by install.php on " . date('Y-m-d H:i') . ".\n"
         . " * Keep this file private: it holds your database password (it is git-ignored).\n"
         . " * To start over, delete this file and the database, then open install.php again.\n"
         . " */\n\n"
         . "return [\n"
         . "    // --- MySQL / MariaDB ---\n"
         . "    'db_host'    => " . $v($db['host']) . ",\n"
         . "    'db_port'    => " . (int)$db['port'] . ",\n"
         . "    'db_name'    => " . $v($db['name']) . ",\n"
         . "    'db_user'    => " . $v($db['user']) . ",\n"
         . "    'db_pass'    => " . $pass . "\n"
         . "    'db_charset' => 'utf8mb4',\n\n"
         . "    // Shown in the header and the browser tab.\n"
         . "    'app_name'   => " . $v($appName) . ",\n\n"
         . "    // Your local time zone (https://www.php.net/manual/en/timezones.php),\n"
         . "    // e.g. 'Asia/Bangkok', 'Asia/Singapore', 'Europe/London'.\n"
         . "    'timezone'   => " . $v($tz) . ",\n\n"
         . "    // true = install.php refuses to run again.\n"
         . "    'installed'  => true,\n"
         . "];\n";
}

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------
$existing  = ss_existing_config($CONFIG_FILE);
$installed = is_array($existing) && !empty($existing['installed']);
$step      = (string)($_GET['step'] ?? 'check');
$done      = $_SESSION['ss_done'] ?? null;

if ($step === 'done' && $done) {
    $view = 'done';
} elseif ($installed) {
    $view = 'installed';
} else {
    $view = in_array($step, ['check', 'db', 'admin'], true) ? $step : 'check';
}

$reqs    = ss_requirements();
$reqsOk  = !array_filter($reqs, fn($r) => $r[2] && !$r[1]);
if (in_array($view, ['db', 'admin'], true) && !$reqsOk) $view = 'check';
if ($view === 'admin' && empty($_SESSION['ss_db'])) $view = 'db';

$err = '';
$dbForm = $_SESSION['ss_db'] ?? [
    'host' => (string)($existing['db_host'] ?? 'localhost'),
    'port' => (int)($existing['db_port'] ?? 3306),
    'name' => (string)($existing['db_name'] ?? 'packdee'),
    'user' => (string)($existing['db_user'] ?? 'root'),
];
$shopForm = $_SESSION['ss_shop'] ?? [
    'app_name' => 'PackDee', 'admin_name' => 'Admin', 'username' => 'admin', 'pin' => '1234', 'demo' => true,
    'timezone' => date_default_timezone_get(),
];

// --- Step 2: database ------------------------------------------------------
if ($view === 'db' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = [
        'host' => trim((string)($_POST['host'] ?? '')),
        'port' => (int)($_POST['port'] ?? 0),
        'name' => trim((string)($_POST['name'] ?? '')),
        'user' => trim((string)($_POST['user'] ?? '')),
        'pass' => (string)($_POST['pass'] ?? ''),
    ];
    $dbForm = $db;
    if (!ss_csrf_ok()) {
        $err = 'This page expired. Try again.';
    } elseif (!preg_match('/^[A-Za-z0-9._\-]+$/', $db['host'])) {
        $err = 'Server: letters, numbers, dots and dashes only (usually localhost).';
    } elseif ($db['port'] < 1 || $db['port'] > 65535) {
        $err = 'Port: a number such as 3306.';
    } elseif (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $db['name'])) {
        $err = 'Database name: letters, numbers and _ only, e.g. packdee.';
    } elseif ($db['user'] === '' || strlen($db['user']) > 80) {
        $err = 'Enter the MySQL username (XAMPP: root).';
    } else {
        try {
            $pdo = ss_connect($db, false);
            try {
                $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $db['name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (PDOException $e) {
                // No CREATE right is fine if the database is already there.
                $pdo = null;
            }
            $pdo = ss_connect($db, true);
            if (ss_db_in_use($pdo)) {
                $err = 'Database “' . $db['name'] . '” already holds a PackDee install. Pick another name, or delete that database in phpMyAdmin to start fresh.';
            } else {
                $_SESSION['ss_db'] = $db;
                ss_redirect('admin');
            }
        } catch (PDOException $e) {
            $err = ss_db_error($e, $db);
        }
    }
}

// --- Step 3: shop + admin, then install ------------------------------------
if ($view === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = [
        'app_name'   => trim((string)($_POST['app_name'] ?? '')),
        'admin_name' => trim((string)($_POST['admin_name'] ?? '')),
        'username'   => strtolower(trim((string)($_POST['username'] ?? ''))),
        'pin'        => trim((string)($_POST['pin'] ?? '')),
        'demo'       => !empty($_POST['demo']),
        'timezone'   => trim((string)($_POST['timezone'] ?? '')),
    ];
    $shopForm = $f;
    if (!ss_csrf_ok()) {
        $err = 'This page expired. Try again.';
    } elseif ($f['app_name'] === '' || mb_strlen($f['app_name']) > 60) {
        $err = 'Shop name: 1–60 characters.';
    } elseif ($f['admin_name'] === '' || mb_strlen($f['admin_name']) > 80) {
        $err = 'Your name: 1–80 characters.';
    } elseif (!preg_match('/^[a-z0-9._\-]{2,40}$/', $f['username'])) {
        $err = 'Username: 2–40 letters, numbers, dots, dashes or _.';
    } elseif (!preg_match('/^\d{4,8}$/', $f['pin'])) {
        $err = 'PIN: 4–8 digits.';
    } elseif ($f['demo'] && $f['username'] === 'staff') {
        $err = '“staff” is the demo packer’s username. Choose another.';
    } elseif (!in_array($f['timezone'], timezone_identifiers_list(), true)) {
        $err = 'Time zone: pick one from the list, e.g. Europe/London.';
    } else {
        // "Today", and the demo's three weeks of history, follow the shop's own clock.
        date_default_timezone_set($f['timezone']);
        $db  = $_SESSION['ss_db'];
        $log = [];
        try {
            $pdo = ss_connect($db, true);
            if (ss_db_in_use($pdo)) throw new RuntimeException('Database “' . $db['name'] . '” already holds a PackDee install. Go back and pick another name.');
            foreach (run_migrations($pdo) as $line) $log[] = $line;
            // Tables are built (DDL can't be rolled back); the rows go in all-or-nothing,
            // so a failed demo seed leaves an empty database that can simply be retried.
            $pdo->beginTransaction();
            try {
                if (seed_pick_sources($pdo)) $log[] = 'Added order sources: TikTok, Shopee, Manual.';
                $adminId = create_app_user($pdo, $f['admin_name'], $f['username'], $f['pin'], 'admin');
                $log[] = 'Created admin “' . $f['username'] . '”.';
                if ($f['demo']) {
                    foreach (seed_demo_data($pdo, ['id' => $adminId, 'name' => $f['admin_name']]) as $line) $log[] = $line;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            $up = __DIR__ . '/uploads';
            if (!is_dir($up)) @mkdir($up, 0755, true);

            $php = ss_config_php($db, $f['app_name'], false, $f['timezone']);
            $written = @file_put_contents($CONFIG_FILE, $php, LOCK_EX) !== false;
            if ($written) $log[] = 'Saved config.php.';

            $_SESSION['ss_done'] = [
                'app_name' => $f['app_name'], 'username' => $f['username'], 'pin_default' => $f['pin'] === '1234', 'demo' => $f['demo'],
                'log' => $log, 'db_name' => $db['name'],
                'manual' => $written ? null : ss_config_php($db, $f['app_name'], $db['pass'] !== '', $f['timezone']),
                'pass_placeholder' => !$written && $db['pass'] !== '',
            ];
            unset($_SESSION['ss_db'], $_SESSION['ss_shop']);
            ss_redirect('done');
        } catch (PDOException $e) {
            $err = ss_db_error($e, $db);
        } catch (Throwable $e) {
            $err = $e instanceof RuntimeException ? $e->getMessage() : 'Setup stopped: ' . $e->getMessage();
        }
    }
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
$steps = ['check' => 'Check', 'db' => 'Database', 'admin' => 'Your shop', 'done' => 'Done'];
$cur   = array_search($view, array_keys($steps), true);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Set up · PackDee</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<meta name="theme-color" content="#F5F4F0">
<link rel="stylesheet" href="assets/app.css?v=<?= ss_h(defined('APP_VERSION') ? APP_VERSION : '1') ?>">
<style>
  .ss-wrap{max-width:560px;margin:0 auto;padding:28px 16px 48px}
  .ss-head{display:flex;align-items:center;gap:12px;margin:0 0 18px}
  .ss-head img{height:28px;width:auto;display:block}
  .ss-head span{color:var(--muted,#6B7079);font:600 11px/1 var(--mono,monospace);letter-spacing:.1em;text-transform:uppercase;padding-top:4px}
  .ss-steps{display:flex;gap:5px;margin:0 0 16px;padding:0;list-style:none;flex-wrap:wrap}
  .ss-steps li{font:600 11px/1.3 var(--mono,monospace);letter-spacing:.04em;text-transform:uppercase;padding:5px 8px;border-radius:var(--r-sm,4px);background:var(--card,#fff);border:1px solid var(--line,#D9D8D2);color:var(--muted,#6B7079)}
  .ss-steps li.on{background:var(--ink,#1F2228);border-color:var(--ink,#1F2228);color:#fff}
  .ss-steps li.past{color:var(--ink,#1F2228)}
  .ss-wrap h1{font-size:22px;margin:0 0 6px}
  .ss-lead{color:var(--muted,#6B7079);margin:0 0 16px}
  .ss-req{list-style:none;margin:0 0 16px;padding:0}
  .ss-req li{display:flex;gap:10px;padding:10px 0;border-top:1px solid var(--line,#D9D8D2)}
  .ss-req li:first-child{border-top:0}
  .ss-req .mk{flex:0 0 22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;color:#fff}
  .ss-req .mk.ok{background:var(--ok,#1F7A4D)} .ss-req .mk.no{background:var(--stamp,#D42A2F)} .ss-req .mk.warn{background:var(--muted,#6B7079)}
  .ss-req small{display:block;color:var(--muted,#6B7079);margin-top:3px;line-height:1.4}
  .ss-row{display:grid;grid-template-columns:1fr 110px;gap:10px}
  .ss-check{display:flex;gap:10px;align-items:flex-start;color:var(--ink,#1F2228);font-size:15px}
  .ss-check input{width:20px;height:20px;margin:1px 0 0;flex:0 0 auto}
  .ss-check small{display:block;color:var(--muted,#6B7079);font-size:13px}
  .ss-hint{font-size:12px;color:var(--muted,#6B7079);margin:-6px 0 12px}
  .ss-cred{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;margin:0 0 16px;font-size:15px}
  .ss-cred dt{color:var(--muted,#6B7079)} .ss-cred dd{margin:0;font-weight:600}
  .ss-cred code,.ss-wrap code{font-family:var(--mono,monospace);font-size:.92em}
  .ss-log{font-size:13px;color:var(--muted,#6B7079);padding-left:18px;margin:0 0 4px}
  .ss-wrap textarea{font-family:var(--mono,monospace);font-size:12px;min-height:280px}
  .ss-ok{color:var(--ok,#1F7A4D);font-weight:600}
  .ss-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
  .ss-actions .btn{flex:1 1 auto}
  ol.ss-how{padding-left:20px;margin:0 0 16px} ol.ss-how li{margin:0 0 8px}
  .ss-foot{margin:22px 0 0;text-align:center;color:var(--muted,#6B7079);font-size:12px}
</style>
</head>
<body>
<div class="ss-wrap">
  <div class="ss-head"><img src="assets/logo-compact.svg" alt="PackDee"><span>Setup</span></div>

  <?php if ($view !== 'installed'): ?>
  <ol class="ss-steps">
    <?php $i = 0; foreach ($steps as $k => $label): ?>
      <li class="<?= $i === $cur ? 'on' : ($i < $cur ? 'past' : '') ?>"><?= $i + 1 ?>. <?= ss_h($label) ?></li>
    <?php $i++; endforeach; ?>
  </ol>
  <?php endif; ?>

<?php if ($view === 'check'): ?>
  <div class="card">
    <h1>Check your server</h1>
    <p class="ss-lead">PackDee needs PHP 8 with MySQL support. XAMPP and MAMP have everything.</p>
    <ul class="ss-req">
      <?php foreach ($reqs as [$label, $ok, $required, $hint]): ?>
        <li>
          <span class="mk <?= $ok ? 'ok' : ($required ? 'no' : 'warn') ?>" aria-hidden="true"><?= $ok ? '✓' : ($required ? '✗' : '!') ?></span>
          <span><?= ss_h($label) ?><?= !$ok && !$required ? ' <em class="note">(optional)</em>' : '' ?>
            <?php if (!$ok): ?><small><?= ss_h($hint) ?></small><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="note">The phone camera only works over HTTPS. On this computer, <code>localhost</code> works with a webcam.</p>
    <?php if ($reqsOk): ?>
      <a class="btn primary big" href="install.php?step=db">Continue</a>
    <?php else: ?>
      <p class="err">Fix the red items, then reload this page.</p>
      <a class="btn big" href="install.php">Check again</a>
    <?php endif; ?>
  </div>

<?php elseif ($view === 'db'): ?>
  <form class="card" method="post" action="install.php?step=db" autocomplete="off">
    <h1>Connect to MySQL</h1>
    <p class="ss-lead">Start <b>Apache</b> and <b>MySQL</b> in the XAMPP Control Panel first. The XAMPP defaults are filled in.</p>
    <?php if ($err): ?><p class="err" role="alert"><?= ss_h($err) ?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= ss_h(ss_csrf()) ?>">
    <div class="ss-row">
      <label>Server<input name="host" value="<?= ss_h($dbForm['host']) ?>" required autocapitalize="none" spellcheck="false"></label>
      <label>Port<input name="port" value="<?= (int)$dbForm['port'] ?>" inputmode="numeric" required></label>
    </div>
    <p class="ss-hint">MAMP on a Mac: port 8889, password root.</p>
    <label>Database name<input name="name" value="<?= ss_h($dbForm['name']) ?>" required autocapitalize="none" spellcheck="false"></label>
    <p class="ss-hint">Created for you if it doesn’t exist.</p>
    <label>Username<input name="user" value="<?= ss_h($dbForm['user']) ?>" required autocapitalize="none" spellcheck="false"></label>
    <label>Password<input name="pass" type="password" value="" placeholder="Empty on XAMPP" autocomplete="new-password"></label>
    <div class="ss-actions">
      <button class="btn primary big" type="submit">Test &amp; continue</button>
    </div>
  </form>

<?php elseif ($view === 'admin'): ?>
  <form class="card" method="post" action="install.php?step=admin" autocomplete="off">
    <h1>Your shop</h1>
    <p class="ss-lead">Connected to <code><?= ss_h($_SESSION['ss_db']['name']) ?></code>. Now the first admin.</p>
    <?php if ($err): ?><p class="err" role="alert"><?= ss_h($err) ?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= ss_h(ss_csrf()) ?>">
    <label>Shop name<input name="app_name" value="<?= ss_h($shopForm['app_name']) ?>" maxlength="60" required></label>
    <label>Your name<input name="admin_name" value="<?= ss_h($shopForm['admin_name']) ?>" maxlength="80" required></label>
    <div class="ss-row">
      <label>Username<input name="username" value="<?= ss_h($shopForm['username']) ?>" maxlength="40" required autocapitalize="none" spellcheck="false"></label>
      <label>PIN<input name="pin" type="password" value="<?= ss_h($shopForm['pin']) ?>" inputmode="numeric" autocomplete="new-password" pattern="\d{4,8}" maxlength="8" required></label>
    </div>
    <p class="ss-hint">PIN is 4–8 digits. Default 1234 — type your own or change it later in Users.</p>
    <label>Time zone<input name="timezone" id="ssTz" value="<?= ss_h($shopForm['timezone']) ?>" list="ssTzList" required autocapitalize="none" spellcheck="false"></label>
    <datalist id="ssTzList"><?php foreach (timezone_identifiers_list() as $z): ?><option value="<?= ss_h($z) ?>"><?php endforeach; ?></datalist>
    <p class="ss-hint">Sets when “today” starts. Filled in from this computer.</p>
    <label class="ss-check"><input type="checkbox" name="demo" value="1"<?= $shopForm['demo'] ? ' checked' : '' ?>>
      <span>Load demo data<small>12 sample products with three weeks of orders, refills and history, plus a demo packer (staff / 1111). Untick for an empty shop.</small></span></label>
    <div class="ss-actions">
      <button class="btn primary big" type="submit">Install</button>
    </div>
    <p class="note" style="margin:12px 0 0"><a href="install.php?step=db">← Change database</a></p>
  </form>
  <script>
    // Start from this browser's own time zone rather than the server's default.
    (function () {
      var f = document.getElementById('ssTz'), z = '';
      try { z = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
      if (z && f.value === <?= json_encode(date_default_timezone_get()) ?> && document.querySelector('#ssTzList option[value="' + z + '"]')) f.value = z;
    })();
  </script>

<?php elseif ($view === 'done'): ?>
  <div class="card">
    <h1>All set</h1>
    <?php if ($done['manual']): ?>
      <p class="err">One last step: this folder isn’t writable, so save config.php yourself.</p>
      <ol class="ss-how">
        <li>Create a file named <code>config.php</code> in <code><?= ss_h(__DIR__) ?></code>.</li>
        <li>Paste everything below into it and save.<?= $done['pass_placeholder'] ? ' Type your MySQL password where it says so.' : '' ?></li>
        <li>Then open PackDee.</li>
      </ol>
      <textarea readonly onclick="this.select()"><?= ss_h($done['manual']) ?></textarea>
    <?php else: ?>
      <p class="ss-lead"><span class="ss-ok">✓ <?= ss_h($done['app_name']) ?> is installed.</span> Sign in with:</p>
    <?php endif; ?>
    <dl class="ss-cred">
      <dt>Username</dt><dd><code><?= ss_h($done['username']) ?></code></dd>
      <dt>PIN</dt><dd><?= !empty($done['pin_default']) ? '<code>1234</code>' : 'The PIN you chose' ?></dd>
      <?php if ($done['demo']): ?><dt>Demo packer</dt><dd><code>staff</code> / <code>1111</code></dd><?php endif; ?>
    </dl>
    <a class="btn primary big" href="login.php">Open PackDee → Sign in</a>
    <p class="note" style="margin:14px 0 6px">Change PINs any time in Users. This page now refuses to run again, so it’s safe to leave it here.</p>
    <details><summary class="note">What setup did</summary>
      <ul class="ss-log"><?php foreach ($done['log'] as $line): ?><li><?= ss_h($line) ?></li><?php endforeach; ?></ul>
    </details>
  </div>
  <?php if (!$done['manual']) unset($_SESSION['ss_done']); ?>

<?php else: /* installed */ ?>
  <div class="card">
    <h1>Already installed</h1>
    <p class="ss-lead">PackDee is set up<?= !empty($existing['db_name']) ? ' with the database <code>' . ss_h($existing['db_name']) . '</code>' : '' ?>.</p>
    <a class="btn primary big" href="login.php">Open PackDee</a>
    <h2 style="font-size:16px;margin:22px 0 8px">Start over</h2>
    <ol class="ss-how">
      <li>Delete <code>config.php</code> from <code><?= ss_h(__DIR__) ?></code>.</li>
      <li>In phpMyAdmin (<code>http://localhost/phpmyadmin</code>) open the database<?= !empty($existing['db_name']) ? ' <code>' . ss_h($existing['db_name']) . '</code>' : '' ?> → Operations → Drop the database. This deletes all its data.</li>
      <li>Open <code>install.php</code> again.</li>
    </ol>
    <p class="note">Upgrading to a newer version? Copy the new files over, sign in as admin and open <code>migrate.php</code> once.</p>
  </div>
<?php endif; ?>
  <p class="ss-foot">PackDee is free, by AI ดิวะ.</p>
</div>
</body>
</html>
