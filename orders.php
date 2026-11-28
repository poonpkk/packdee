<?php
/** Orders — browse parcels, confirm a leftover backlog, edit, cancel, mark returned.
 *
 *  Packing itself is pack.php. Pack deducts stock at the scan, so it never leaves an
 *  order unconfirmed; the Unconfirmed tab is for open orders left over from other
 *  flows and is shown only while there are any.
 *
 *  Courier status is not tracked, so the tabs follow what this app records itself:
 *  packed, returned (api/order_return.php), cancelled. Returned must stay reachable
 *  from every packed parcel. */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/orders.php';
$u = require_login();

$counts = db()->query("SELECT
        SUM(status IN ('open','packing')) unconfirmed,
        SUM(status = 'packed' AND (ship_status IS NULL OR ship_status <> 'returned')) packed,
        SUM(status = 'packed' AND ship_status = 'returned') returned,
        SUM(status = 'cancelled') cancelled
    FROM orders")->fetch();
$unconfirmed = (int)$counts['unconfirmed'];

$where = [
    'unconfirmed' => "o.status IN ('open','packing')",
    'packed'      => "o.status = 'packed' AND (o.ship_status IS NULL OR o.ship_status <> 'returned')",
    'returned'    => "o.status = 'packed' AND o.ship_status = 'returned'",
    'cancelled'   => "o.status = 'cancelled'",
    'all'         => '1',
];
// Old links (?show=waiting/shipped/done) and an Unconfirmed tab that has just
// emptied both fall back to Packed.
$filter = (string)($_GET['show'] ?? 'packed');
if (!isset($where[$filter]) || ($filter === 'unconfirmed' && $unconfirmed === 0)) $filter = 'packed';
$where = $where[$filter];

/*
 * Search, and what it deliberately ignores.
 *
 * A search looks across EVERY status, not just the open tab. You search because a
 * parcel is in your hand and you want to know what happened to it — being told
 * "no results" because it was delivered last week and you were on Waiting is the
 * wrong answer to that question. The tab is a browsing aid; the search is a
 * lookup, and the screen says which one is in force.
 *
 * Matches a tracking number (whole or partial), an order number, the note, the
 * source, or the name of anything in the box.
 */
$q = trim((string)($_GET['q'] ?? ''));
$params = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $where = "(o.tracking LIKE ? OR o.note LIKE ? OR o.source LIKE ? OR o.id = ?
               OR EXISTS (SELECT 1 FROM order_items oi JOIN items i ON i.id = oi.item_id
                          WHERE oi.order_id = o.id AND i.name LIKE ?))";
    $params = [$like, $like, $like, ctype_digit($q) ? (int)$q : 0, $like];
}

// ---- pagination ----
// Whitelisted so the value can be interpolated into LIMIT/OFFSET safely.
$perOpts = [25, 50, 100];
$per = (int)($_GET['per'] ?? 25);
if (!in_array($per, $perOpts, true)) $per = 25;

$cs = db()->prepare("SELECT COUNT(*) FROM orders o WHERE $where");
$cs->execute($params);
$total = (int)$cs->fetchColumn();

$pages  = max(1, (int)ceil($total / $per));
$page   = max(1, (int)($_GET['page'] ?? 1));
if ($page > $pages) $page = $pages;      // a filter change can shrink the result set
$offset = ($page - 1) * $per;

$st = db()->prepare("SELECT o.* FROM orders o WHERE $where ORDER BY o.id DESC LIMIT $per OFFSET $offset");
$st->execute($params);
$rows = $st->fetchAll();
$orders = array_map(function ($o) {
    $o['lines'] = get_order_lines((int)$o['id']);
    return $o;
}, $rows);

/** Link to another page of the same view, keeping whatever is in force. */
$pageUrl = function (int $p) use ($filter, $q, $per): string {
    return base_url('orders.php') . '?' . http_build_query(
        ['show' => $filter, 'q' => $q, 'per' => $per, 'page' => $p]);
};

$labels    = order_status_labels();
$locLabels = get_location_labels();
$returnsTo = (string)get_setting('returns_location', '');
// The Settings returns location is offered even before anything has been returned there.
if ($returnsTo !== '' && !in_array($returnsTo, $locLabels, true)) array_unshift($locLabels, $returnsTo);
$srcInfo = [];
foreach (db()->query('SELECT label, color, icon_path FROM pick_sources')->fetchAll() as $sr) $srcInfo[(string)$sr['label']] = $sr;

header_html(t('nav.orders'), 'orders', base_url('index.php'), ['i18n' => ['js.orders.', 'js.histscan.', 'js.scanner.']]);
?>
<div id="ordApp" class="ordapp"
     data-csrf="<?= e(csrf_token()) ?>"
     data-api-pack="<?= e(base_url('api/order_pack.php')) ?>"
     data-api-cancel="<?= e(base_url('api/order_cancel.php')) ?>"
     data-api-confirm="<?= e(base_url('api/session_confirm.php')) ?>"
     data-api-return="<?= e(base_url('api/order_return.php')) ?>"
     data-focus="<?= (int)($_GET['focus'] ?? 0) ?>">

  <div class="bar">
    <h1><?= te('nav.orders') ?></h1>
  </div>

  <?php /* Same markup hooks as History so assets/histscan.js drives both —
           the scan just types the code into the box and submits. */ ?>
  <form class="filters ord-bar" id="ordForm" method="get" action="<?= e(base_url('orders.php')) ?>">
    <input type="hidden" name="show" value="<?= e($filter) ?>">
    <div class="ord-q"><?= icon('search') ?><input type="search" name="q" value="<?= e($q) ?>"
           placeholder="<?= te('orders.search') ?>" aria-label="<?= te('orders.search') ?>" enterkeyhint="search"></div>
    <button type="button" id="histScanBtn" class="btn ord-iconbtn" aria-label="<?= te('orders.scan_label') ?>"><?= icon('scan') ?></button>
    <a class="btn primary" href="<?= e(base_url('pack.php')) ?>"><?= icon('pack') ?> <?= te('nav.pack') ?></a>
  </form>
  <?php if ($q !== ''): ?>
    <a class="ord-clear" href="<?= e(base_url('orders.php?show=' . $filter)) ?>"><?= icon('x') ?> <?= te('orders.clear_search') ?></a>
  <?php endif; ?>
  <span class="note" id="histScanNote"></span>
  <div id="histReader" class="hidden"></div>

  <?php if ($q !== ''): ?>
    <?php // Say plainly that the tabs are not in force, or "no results" reads as a lie. ?>
    <p class="note"><?= str_replace("\x01", '<b>' . (int)$total . '</b>', te('orders.results', ['n' => $total, 'b' => "\x01"])) ?> · <?= te('orders.all_statuses') ?></p>
  <?php endif; ?>

  <?php
    $tabs = [];
    if ($unconfirmed > 0) $tabs['unconfirmed'] = t('ord.status.packing') . ' · ' . $unconfirmed;
    $tabs += [
        'packed'    => t('status.packed') . ' · '    . (int)$counts['packed'],
        'returned'  => t('status.returned') . ' · '  . (int)$counts['returned'],
        'cancelled' => t('status.cancelled') . ' · ' . (int)$counts['cancelled'],
        'all'       => t('common.all'),
    ];
  ?>
  <div class="chips">
    <?php foreach ($tabs as $k => $label): ?>
      <a class="chip-btn <?= $filter === $k ? 'on' : '' ?>"
         href="<?= e(base_url('orders.php?' . http_build_query(['show' => $k, 'per' => $per]))) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>

  <?php
    // Only offer "confirm everything" when something is actually waiting to be
    // confirmed. Counted with its own query, NOT from $orders: since this page
    // paginates, a count off the current page would say "Confirm 3" while
    // api/session_confirm.php — which works from get_session_orders(), not from what
    // you can see — confirms every ready parcel there is. The number on the button
    // has to be the number the button acts on.
    $ready = $unconfirmed === 0 ? 0 : (int) db()->query(
        "SELECT COUNT(*) FROM orders o
         WHERE o.status IN ('open','packing')
           AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id)
           AND NOT EXISTS (SELECT 1 FROM order_items oi
                           WHERE oi.order_id = o.id AND oi.packed_qty < oi.qty)")->fetchColumn();
  ?>
  <p id="bulkErr" class="result err hidden"></p>
  <?php if ($ready > 0): ?>
    <div class="ready-strip">
      <span><?= str_replace("\x01", '<b>' . $ready . '</b>', te('orders.ready', ['b' => "\x01"])) ?></span>
      <button id="confirmReady" class="btn primary"><?= te('orders.confirm_n', ['n' => $ready]) ?></button>
    </div>
  <?php endif; ?>

  <?php if (!$orders): ?>
    <p class="hint"><?= te('orders.empty') ?></p>
  <?php endif; ?>

  <div class="orderlist">
    <?php foreach ($orders as $o):
      $p = order_progress($o);
      $waiting = in_array($o['status'], ['open', 'packing'], true);
      $disp = order_display_status($o);
      $src = $srcInfo[(string)$o['source']] ?? null;
      $when = ($o['status'] === 'packed' && !empty($o['packed_at'])) ? $o['packed_at'] : $o['created_at']; ?>
      <div class="mp-order od-card <?= $waiting && !$p['done'] ? 'warn' : '' ?>" id="order<?= (int)$o['id'] ?>" data-id="<?= (int)$o['id'] ?>">
        <div class="od-h">
          <b class="od-id">#<?= (int)$o['id'] ?></b>
          <span class="od-src"<?= $src ? ' style="--src:' . e($src['color']) . '"' : '' ?>>
            <?php if ($src && $src['icon_path']): ?><img src="<?= e(base_url($src['icon_path'])) ?>" alt="">
            <?php else: ?><i></i><?php endif; ?><?= e($o['source']) ?></span>
          <span class="ostatus <?= e($disp) ?>"><?= e($labels[$disp] ?? $disp) ?></span>
        </div>
        <div class="od-m">
          <?php if ($o['tracking']): ?><span class="od-trk"><?= e($o['tracking']) ?></span><?php endif; ?>
          <?php if (!empty($o['slip_image'])): ?>
            <a class="od-lbl" href="<?= e(base_url($o['slip_image'])) ?>" target="_blank"><?= icon('image') ?> <?= te('orders.label') ?></a>
          <?php endif; ?>
          <span class="od-when"><?= e(tdate('j M H:i', strtotime((string)$when) ?: null)) ?></span>
        </div>
        <div class="od-lines">
          <?php foreach ($o['lines'] as $l): ?>
            <span class="sc-chip <?= (int)$l['packed_qty'] >= (int)$l['qty'] ? 'done' : '' ?>"<?= item_style((int)$l['item_id']) ?>><?= e($l['name']) ?> <b>×<?= (int)$l['qty'] ?></b></span>
          <?php endforeach; ?>
        </div>

        <?php if (note_label($o['note'] ?? '') !== ''): ?><p class="od-note"><?= e(order_note_label($o['note'])) ?></p><?php endif; ?>
        <?php if ($disp === 'returned'): ?>
          <p class="od-note"><?= te('orders.returned_at', ['when' => substr((string)$o['returned_at'], 0, 16)]) ?><?= $o['return_condition'] ? ' · ' . e(in_array($o['return_condition'], ['sealed', 'damaged', 'used'], true) ? t('orders.cond.' . $o['return_condition']) : $o['return_condition']) : '' ?></p>
        <?php endif; ?>

        <?php // An unconfirmed order is complete by construction, it just hasn't had
              // its stock deducted yet. ?>
        <?php if ($waiting): ?>
          <div class="btnrow">
            <button class="btn primary tiny ord-act" data-act="confirm" data-id="<?= (int)$o['id'] ?>"><?= te('orders.confirm') ?></button>
            <a class="btn ghost tiny" href="<?= e(base_url('multipack.php?edit=' . (int)$o['id'])) ?>"><?= icon('edit') ?> <?= te('common.edit') ?></a>
            <button class="btn ghost tiny ord-act" data-act="cancel" data-id="<?= (int)$o['id'] ?>"><?= te('common.cancel') ?></button>
          </div>
        <?php elseif ($o['status'] === 'packed' && $disp !== 'returned'): ?>
          <?php /* Both on every packed parcel; nothing here knows where the courier
                    is. They are different events: Cancel means it never went,
                    Returned means it went and came back. Do not gate Returned on
                    any status field — see the header comment. */ ?>
          <div class="btnrow">
            <button class="btn ghost tiny ord-ret" data-id="<?= (int)$o['id'] ?>"><?= icon('return') ?> <?= te('orders.mark_returned') ?></button>
            <button class="btn ghost tiny ord-act" data-act="cancel" data-id="<?= (int)$o['id'] ?>"><?= te('orders.cancel_restock') ?></button>
          </div>
          <div class="ret-box hidden" id="ret<?= (int)$o['id'] ?>">
            <div class="src-label"><?= te('orders.what_back') ?></div>
            <div class="chips">
              <?php foreach (['sealed', 'damaged', 'used'] as $c): $cl = te('orders.cond.' . $c); ?>
                <button type="button" class="chip-btn ret-cond" data-cond="<?= $c ?>"><?= $cl ?></button>
              <?php endforeach; ?>
            </div>
            <label><?= te('orders.return_to') ?>
              <select class="ret-loc">
                <option value=""><?= te('orders.orig_loc') ?></option>
                <?php foreach ($locLabels as $l): ?>
                  <option value="<?= e($l) ?>" <?= $returnsTo === $l ? 'selected' : '' ?>><?= e($l) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <button class="btn primary ret-go" data-id="<?= (int)$o['id'] ?>"><?= te('orders.restock') ?></button>
          </div>
        <?php endif; ?>
        <p class="result err hidden" id="err<?= (int)$o['id'] ?>"></p>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="pager">
    <select name="per" form="ordForm" class="ord-per" aria-label="<?= te('orders.pg.per') ?>" onchange="this.form.submit()">
      <?php foreach ($perOpts as $o): ?>
        <option value="<?= $o ?>" <?= $per === $o ? 'selected' : '' ?>><?= te('orders.pg.per_n', ['n' => $o]) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="note">
      <?php if ($total > 0): ?>
        <?= te('orders.pg.range', ['from' => $offset + 1, 'to' => min($offset + $per, $total), 'total' => (int)$total]) ?>
      <?php endif; ?>
    </span>
    <?php if ($pages > 1): ?>
      <span class="pbtns">
        <?php if ($page > 1): ?>
          <a class="btn ghost" href="<?= e($pageUrl(1)) ?>"><?= te('orders.pg.first') ?></a>
          <a class="btn ghost" href="<?= e($pageUrl($page - 1)) ?>"><?= icon("back") ?> <?= te('orders.pg.prev') ?></a>
        <?php endif; ?>
        <span class="ppos"><?= te('orders.pg.page', ['page' => $page, 'pages' => $pages]) ?></span>
        <?php if ($page < $pages): ?>
          <a class="btn ghost" href="<?= e($pageUrl($page + 1)) ?>"><?= te('orders.pg.next') ?> <?= icon("chevron") ?></a>
          <a class="btn ghost" href="<?= e($pageUrl($pages)) ?>"><?= te('orders.pg.last') ?></a>
        <?php endif; ?>
      </span>
    <?php endif; ?>
  </div>
</div>

<script src="<?= e(asset_url('assets/scanner.js')) ?>"></script>
<script src="<?= e(asset_url('assets/orders.js')) ?>"></script>
<script src="<?= e(asset_url('assets/histscan.js')) ?>"></script>
<?php footer_html('orders');
