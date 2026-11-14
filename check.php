<?php
require_once __DIR__ . '/lib/layout.php';
$u = require_login();
header_html('Check', 'check', null, ['body_class' => 'ck-page']);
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
    <h1 class="ck-chip ck-title"><?= icon('scan') ?> Check</h1>
    <button type="button" class="ck-chip ck-type" id="ckType"><?= icon('keyboard') ?> Type a code</button>
  </div>

  <section class="ck-recent" id="ckRecentWrap">
    <h2 class="ck-lbl">Recent</h2>
    <div class="ck-list" id="ckRecent"></div>
  </section>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<script src="<?= e(asset_url('assets/scan.js')) ?>"></script>
<?php footer_html('check');
