<?php
require_once __DIR__ . '/lib/auth.php';
boot();
if (current_user()) { header('Location: ' . base_url('index.php')); exit; }

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = client_ip();
    if (login_blocked($ip)) {
        $err = t('login.locked', ['min' => LOGIN_WINDOW_MIN]);
    } else {
        $username = trim($_POST['username'] ?? '');
        $pin      = $_POST['pin'] ?? '';
        $st = db()->prepare('SELECT * FROM users WHERE username = ? AND active = 1');
        $st->execute([$username]);
        $u = $st->fetch();
        if ($u && password_verify($pin, $u['pin_hash'])) {
            clear_login_failures($ip);
            session_regenerate_id(true);
            $_SESSION['uid'] = $u['id'];
            header('Location: ' . base_url('index.php'));
            exit;
        }
        record_login_failure($ip, $username);
        $err = t('login.wrong');
    }
}
$cfg = config();
$pageLang = current_lang();
?><!doctype html>
<html lang="<?= e($pageLang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<meta name="theme-color" content="#F5F4F0">
<title><?= te('login.title') ?> · <?= e($cfg['app_name']) ?></title>
<link rel="icon" href="<?= e(base_url('favicon.ico')) ?>" sizes="any">
<link rel="icon" href="<?= e(base_url('assets/favicon.svg')) ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="<?= e(base_url('assets/icons/apple-touch-icon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/app.css')) ?>">
</head>
<body>
<div class="login-screen">
  <form class="card login" method="post" autocomplete="off">
    <img class="brand-img" src="<?= e(base_url('assets/logo-login.svg')) ?>" alt="<?= te('login.logo_alt') ?>" width="334" height="52">
    <h1><?= te('login.title') ?></h1>
    <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
    <label><?= te('common.username') ?>
      <input name="username" autocapitalize="none" autofocus required>
    </label>
    <label><?= te('common.pin') ?>
      <input class="pin" name="pin" type="password" inputmode="numeric" autocomplete="current-password" pattern="[0-9]*" required>
    </label>
    <button class="btn primary big" type="submit"><?= te('login.submit') ?></button>
  </form>
</div>
</body>
</html>
