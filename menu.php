<?php
/** Mobile menu: every screen, grouped by when you use it, two to a row so
 *  the whole list fits on one phone screen. */
require_once __DIR__ . '/lib/layout.php';
$u = require_login();
$groups = [];
foreach (nav_links($u) as $l) {
    if ($l[0] === 'home') continue;            // Home is on the tab bar
    $groups[$l[5] ?: 'Other'][] = $l;
}

header_html('Menu', 'menu');
?>
<div class="mn-who">
  <span class="mn-av"><?= e(name_initial($u['name'])) ?></span>
  <div><b><?= e($u['name']) ?></b> <span class="tag <?= $u['role'] === 'admin' ? 'admin' : '' ?>"><?= $u['role'] === 'admin' ? 'Admin' : 'Packer' ?></span></div>
  <a class="mn-out" href="<?= e(base_url('logout.php')) ?>"><?= icon('logout') ?> Log out</a>
</div>

<?php foreach ($groups as $name => $links): ?>
  <div class="mn-grp"><?= e($name) ?></div>
  <div class="mn-grid" data-grp="<?= $name === 'Look up' ? 'lookup' : ($name === 'Manage' ? 'manage' : 'daily') ?>">
    <?php foreach ($links as $l): ?>
      <a href="<?= e($l[3]) ?>"><span class="ic"><?= $l[2] ?></span><?= e($l[1]) ?></a>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>

<p class="note mn-ver"><a href="<?= e(base_url('changelog.php')) ?>">PackDee v<?= e(APP_VERSION) ?> · by AI ดิวะ</a></p>
<?php footer_html('menu');
