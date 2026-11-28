<?php
/** Edit an unconfirmed order (Orders → Edit links here with ?edit=<id>).
 *
 *  Packing itself is pack.php, so without ?edit the page redirects there. Only
 *  open/packing orders can be edited: Pack deducts at the scan, so it never leaves
 *  an order unconfirmed.
 *
 *  multipack.js returns to Orders whenever it would have gone back to the label
 *  camera (after Confirm, Cancel, Back, or an order that is no longer open). */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/orders.php';
$editId = (int)($_GET['edit'] ?? 0);
if ($editId <= 0) {
    header('Location: ' . base_url('pack.php'), true, 302);
    exit;
}
$u = require_login();
$sources = get_pick_sources();

// Most-picked first over the last fortnight: the items actually being sold sit
// top-left, so the common order is a couple of taps.
$items = db()->query(
    'SELECT i.id, i.sku, i.name, i.image_path, i.qty,
            (SELECT l.label FROM item_locations l
             WHERE l.item_id = i.id AND l.active = 1
             ORDER BY l.is_primary DESC, l.sort_order, l.id LIMIT 1) AS loc,
            COALESCE((SELECT SUM(-m.delta) FROM movements m
                      WHERE m.item_id = i.id AND m.type = \'pick\'
                        AND m.created_at >= (NOW() - INTERVAL 14 DAY)), 0) AS recent
     FROM items i WHERE i.active = 1
     ORDER BY recent DESC, i.name')->fetchAll();

header_html(t('multipack.title'), 'orders', base_url('orders.php'), ['i18n' => ['js.multipack.', 'js.scanner.', 'common.']]);
?>
<div id="mpApp" class="mpapp" data-no-ptr
     data-csrf="<?= e(csrf_token()) ?>"
     data-api-list="<?= e(base_url('api/orders.php')) ?>"
     data-api-save="<?= e(base_url('api/order_save.php')) ?>"
     data-api-cancel="<?= e(base_url('api/order_cancel.php')) ?>"
     data-api-pack="<?= e(base_url('api/order_pack.php')) ?>"
     data-api-slip="<?= e(base_url('api/slip.php')) ?>"
     data-orders="<?= e(base_url('orders.php')) ?>">

  <?php /* Opens the Orders page: this screen is a scanner, not a queue manager. */ ?>
  <button type="button" class="mp-strip" id="mpStrip">
    <span id="mpStep"><?= te('multipack.order_n', ['id' => $editId]) ?></span>
    <span id="mpWaiting" class="mp-waiting"></span>
  </button>

  <?php /* 1 ─ the label. Never shown in edit mode, but multipack.js binds to it. */ ?>
  <section id="stepScan" class="mp-step hidden">
    <h2 class="scan-mode pick"><?= icon('scan') ?> <?= te('multipack.scan_label') ?></h2>
    <div id="reader" class="reader"></div>
    <p id="scanHint" class="hint"><?= te('multipack.scan_hint') ?></p>
    <div class="mp-alt">
      <input id="trackManual" type="text" maxlength="80" placeholder="<?= te('multipack.tracking') ?>">
      <button id="trackUse" class="btn ghost" type="button"><?= te('multipack.use') ?></button>
    </div>
    <label class="btn ghost big mp-photo">
      <?= te('multipack.photo_instead') ?>
      <input id="slipFile" type="file" accept="image/*" capture="environment" hidden>
    </label>
    <p id="scanErr" class="result err hidden"></p>
  </section>

  <?php /* 2 ─ what's in the box. No tracking field: it's already captured. */ ?>
  <section id="stepItems" class="mp-step hidden">
    <div class="mp-track" id="itemsTrack"></div>

    <div class="src-label"><?= te('common.source') ?> <span class="req">*</span></div>
    <div id="sources" class="sources">
      <?php foreach ($sources as $s): ?>
        <button type="button" class="src-btn" data-label="<?= e($s['label']) ?>"
                data-default="<?= (int)$s['is_default'] ?>" style="--src: <?= e($s['color']) ?>">
          <?php if (!empty($s['icon_path'])): ?><img src="<?= e(base_url($s['icon_path'])) ?>" alt=""><?php endif; ?>
          <span><?= e($s['label']) ?></span>
        </button>
      <?php endforeach; ?>
    </div>

    <div class="src-label"><?= te('common.items') ?></div>
    <div class="itemgrid" id="itemGrid">
      <?php foreach ($items as $it): ?>
        <button type="button" class="itile" data-id="<?= (int)$it['id'] ?>"
                data-name="<?= e($it['name']) ?>" data-stock="<?= (int)$it['qty'] ?>">
          <?php if (!empty($it['image_path'])): ?>
            <img src="<?= e(base_url($it['image_path'])) ?>" alt="">
          <?php else: ?>
            <span class="ph"><?= icon('box') ?></span>
          <?php endif; ?>
          <b><?= e($it['name']) ?></b>
          <small><?= e($it['loc'] ?: '—') ?> · <?= te('multipack.in_stock', ['n' => (int)$it['qty']]) ?></small>
          <span class="qbadge hidden">0</span>
          <span class="minus hidden">&minus;</span>
        </button>
      <?php endforeach; ?>
    </div>

    <input id="noteInput" type="text" maxlength="160" placeholder="<?= te('multipack.note_ph') ?>">
    <p id="itemsErr" class="result err hidden"></p>
    <div class="btnrow">
      <button id="sameAsLast" class="btn ghost hidden" type="button"><?= te('multipack.same_last') ?></button>
      <button id="saveParcel" class="btn primary big"><?= te('multipack.save') ?></button>
    </div>
    <button id="itemsBack" class="btn ghost" type="button"><?= te('multipack.back_label') ?></button>
  </section>

  <?php /* 3 ─ saved, not yet committed. Confirm / Edit / Cancel and nothing else:
              offering "next parcel" here is how unconfirmed parcels pile up. */ ?>
  <section id="stepDone" class="mp-step hidden">
    <div class="pc-done">
      <div class="done-check"><?= icon('tick') ?></div>
      <div class="done-msg" id="doneMsg"><?= te('multipack.ready') ?></div>
    </div>
    <div class="mp-lines" id="doneLines"></div>
    <p class="note"><?= te('multipack.confirm_note') ?></p>
    <p id="doneErr" class="result err hidden"></p>
    <button id="confirmParcel" class="btn primary big"><?= te('multipack.confirm') ?></button>
    <div class="btnrow">
      <button id="editParcel" class="btn ghost"><?= te('common.edit') ?></button>
      <button id="cancelParcel" class="btn ghost"><?= te('multipack.cancel_order') ?></button>
    </div>
  </section>

</div>

<script src="<?= e(asset_url('assets/scanner.js')) ?>"></script>
<script src="<?= e(asset_url('assets/multipack.js')) ?>"></script>
<?php footer_html('orders');
