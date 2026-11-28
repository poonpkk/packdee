<?php
require_once __DIR__ . '/lib/layout.php';
$u = require_login();
header_html(t('nav.check'), 'check', null, ['body_class' => 'ck-page', 'i18n' => ['js.check.', 'js.scanner.']]);
?>
<div id="scanApp" class="ck" data-no-ptr data-mode="check"
     data-csrf="<?= e(csrf_token()) ?>"
     data-api-item="<?= e(base_url('api/item.php')) ?>"
     data-user="<?= e($u['name']) ?>"
     data-palette="<?= e(json_encode(item_palette())) ?>"
     data-colors="<?= e(json_encode((object)item_colors())) ?>"
     data-orders="<?= e(base_url('orders.php')) ?>">

  <div class="pk-cam ck-cam" id="ckCam">
    <div id="ckReader" class="pk-reader"></div>
    <div class="pk-frame" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
    <div class="pk-say" id="ckSay" aria-live="polite"></div>
    <h1 class="ck-chip ck-title"><?= icon('scan') ?> <?= te('nav.check') ?></h1>
    <button type="button" class="ck-chip ck-type" id="ckType"><?= icon('keyboard') ?> <?= te('check.type') ?></button>
  </div>

  <section class="ck-recent" id="ckRecentWrap">
    <h2 class="ck-lbl"><?= te('check.recent') ?></h2>
    <div class="ck-list" id="ckRecent"></div>
  </section>
</div>

<script src="<?= e(asset_url('assets/scanner.js')) ?>"></script>
<script src="<?= e(asset_url('assets/scan.js')) ?>"></script>
<?php footer_html('check');
