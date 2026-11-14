<?php
/** Count — audit a pile of sealed boxes before the courier takes them.
 *
 *  Same shape as Pack: open the camera, scan label after label. The
 *  difference is that Count writes NOTHING. It reads what each parcel is recorded
 *  as holding and tallies it up, so you can check the system against the trolley.
 *
 *  A label with no order behind it gets the full-screen red alert, because that is
 *  a box about to ship with no record anywhere — the one thing this screen exists
 *  to catch. */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/orders.php';
require_login();

header_html('Count', 'count', base_url('index.php'), ['body_class' => 'cn-page']);
?>
<div id="cnApp" class="cn" data-no-ptr
     data-api-lookup="<?= e(base_url('api/count_lookup.php')) ?>"
     data-palette="<?= e(json_encode(item_palette())) ?>"
     data-orders="<?= e(base_url('orders.php')) ?>">

  <div class="pk-cam cn-cam" id="cnCam">
    <div id="cnReader" class="pk-reader"></div>
    <div class="pk-frame" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
    <div class="pk-say" id="cnSay" aria-live="polite"></div>
    <a class="ck-chip ck-back" href="<?= e(base_url('index.php')) ?>" aria-label="Back"><?= icon('back') ?></a>
    <h1 class="ck-chip ck-title"><?= icon('count') ?> Count</h1>
    <button type="button" class="ck-chip ck-type" id="cnType"><?= icon('keyboard') ?> Type a code</button>
  </div>

  <div class="cn-tally" role="group" aria-label="Tally">
    <div><b id="cnParcels">0</b><small>Parcels</small></div>
    <div><b id="cnUnits">0</b><small>Units</small></div>
    <div id="cnBadCell"><b id="cnBad">0</b><small>Issues</small></div>
  </div>

  <div class="cn-scroll">
    <div class="cn-sec"><h2 class="ck-lbl">Parcels</h2></div>
    <div id="cnList" class="ck-list"></div>
    <div class="cn-sec"><h2 class="ck-lbl">Totals</h2></div>
    <div id="cnTotals" class="ck-list"></div>
  </div>

  <div class="cn-bar">
    <button type="button" id="cnReset" class="btn ghost">Start over</button>
    <button type="button" id="cnStop" class="btn primary">Done</button>
  </div>

  <!-- Full-screen stop sign: a box with no record must not slip past. -->
  <div id="cnFlash" class="wrong-flash hidden">
    <div class="wf-x"><?= icon('x') ?></div>
    <div class="wf-msg" id="cnFlashMsg">Not recorded</div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<script src="<?= e(asset_url('assets/count.js')) ?>"></script>
<?php footer_html('count'); ?>
