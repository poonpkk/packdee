<?php
/** One combined list for one trip to the racks: every unpacked order's lines
 *  added up per SKU, then a per-bin breakdown for sorting at the pack table. */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/orders.php';
require_login();

$orders = array_values(array_filter(get_session_orders(), function ($o) {
    return in_array($o['status'], ORDER_LIVE_STATUSES, true);
}));

// Totals per SKU, with the rack to walk to and what's actually on it.
$totals = [];
foreach ($orders as $o) {
    foreach ($o['lines'] as $l) {
        $id = (int)$l['item_id'];
        if (!isset($totals[$id])) {
            $totals[$id] = ['name' => $l['name'], 'sku' => $l['sku'], 'need' => 0, 'image_path' => $l['image_path']];
        }
        $totals[$id]['need'] += (int)$l['qty'];
    }
}
if ($totals) {
    $in = implode(',', array_fill(0, count($totals), '?'));
    $st = db()->prepare("SELECT i.id, i.qty AS total_qty,
                                (SELECT l.label FROM item_locations l
                                 WHERE l.item_id = i.id AND l.active = 1
                                 ORDER BY l.is_primary DESC, l.sort_order, l.id LIMIT 1) AS loc,
                                (SELECT l.qty FROM item_locations l
                                 WHERE l.item_id = i.id AND l.active = 1
                                 ORDER BY l.is_primary DESC, l.sort_order, l.id LIMIT 1) AS loc_qty
                         FROM items i WHERE i.id IN ($in)");
    $st->execute(array_keys($totals));
    foreach ($st->fetchAll() as $r) {
        $totals[(int)$r['id']]['loc']      = $r['loc'];
        $totals[(int)$r['id']]['loc_qty']  = (int)$r['loc_qty'];
        $totals[(int)$r['id']]['total_qty'] = (int)$r['total_qty'];
    }
}
uasort($totals, fn($a, $b) => strcasecmp($a['loc'] ?? '', $b['loc'] ?? '') ?: strcasecmp($a['name'], $b['name']));

header_html(t('picklist.title'), 'orders', base_url('orders.php'));
?>
<div class="bar">
  <h1><?= te('picklist.title') ?></h1>
  <div class="row">
    <a class="btn primary" href="<?= e(base_url('pack.php')) ?>"><?= te('nav.pack') ?></a>
  </div>
</div>

<?php if (!$orders): ?>
  <p class="note"><?= te('picklist.empty') ?></p>
<?php else: ?>

  <p class="note"><?= te('picklist.orders', ['n' => count($orders)]) ?> ·
     <?= te('picklist.to_collect', ['n' => array_sum(array_column($totals, 'need'))]) ?></p>

  <div class="picklist">
    <?php foreach ($totals as $t):
      $short = ($t['loc_qty'] ?? 0) < $t['need']; ?>
      <div class="pl-row <?= $short ? 'short' : '' ?>">
        <div class="pl-qty"><?= (int)$t['need'] ?></div>
        <div class="pl-meta">
          <div class="pl-name"><?= e($t['name']) ?></div>
          <div class="pl-loc"><?= e($t['loc'] ?: '—') ?>
            <?php if ($short): ?>
              <strong class="pl-short"><?= te('picklist.only', ['n' => (int)($t['loc_qty'] ?? 0)]) ?></strong>
            <?php else: ?>
              <span class="pl-have">· <?= te('picklist.there', ['n' => (int)($t['loc_qty'] ?? 0)]) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="section-h"><h2><?= te('picklist.bins') ?></h2></div>
  <div class="binlist">
    <?php foreach ($orders as $o): ?>
      <div class="bl-row">
        <span class="bin-badge">#<?= (int)$o['id'] ?></span>
        <span class="bl-lines">
          <?= e(implode(', ', array_map(fn($l) => (int)$l['qty'] . '× ' . $l['name'], $o['lines']))) ?>
        </span>
        <span class="osrc"><?= e($o['source']) ?></span>
      </div>
    <?php endforeach; ?>
  </div>

<?php endif;
footer_html('orders');
