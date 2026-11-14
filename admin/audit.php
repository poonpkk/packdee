<?php
/**
 * Stock audit — where the shelf count and the books disagree, and why.
 *
 * READ ONLY. Nothing here writes stock, movements or orders; it only asks the
 * database questions. One rack a unit short and the next a unit over is not
 * stock going missing — it is one pick
 * landing on the wrong location. Units do not move between racks by themselves,
 * so an equal-and-opposite pair is always a routing problem.
 *
 * Four checks, cheapest and most conclusive first:
 *   A  items.qty vs the sum of its locations — the two must always agree.
 *   B  items.qty vs the newest movement's qty_after — if these differ, stock
 *      changed without a movement being written, which nothing should ever do.
 *   C  breaks in the movement chain: each qty_after should equal the previous
 *      one plus this delta. A break is an unlogged write or an edited record.
 *   D  misrouting risk: for a SKU on several shelves, how picks were spread
 *      across them. This is the one that finds the rack-to-rack drift.
 */
require_once __DIR__ . '/../lib/layout.php';
require_admin();

// ---- A: item total vs the sum of its locations -----------------------------
$driftTotals = db()->query(
    'SELECT i.id, i.sku, i.name, i.qty AS total,
            COALESCE(SUM(l.qty), 0) AS loc_sum
     FROM items i
     LEFT JOIN item_locations l ON l.item_id = i.id AND l.active = 1
     WHERE i.active = 1
     GROUP BY i.id, i.sku, i.name, i.qty
     HAVING i.qty <> COALESCE(SUM(l.qty), 0)
     ORDER BY ABS(i.qty - COALESCE(SUM(l.qty), 0)) DESC')->fetchAll();

// ---- B: item total vs what the last movement said it would be --------------
// qty_after is the ITEM total after that movement, so the newest one is a claim
// about what items.qty should be right now.
$driftLast = db()->query(
    'SELECT i.id, i.sku, i.name, i.qty AS total, m.qty_after, m.created_at, m.type, m.user_name
     FROM items i
     JOIN movements m ON m.id = (SELECT MAX(m2.id) FROM movements m2 WHERE m2.item_id = i.id)
     WHERE i.active = 1 AND i.qty <> m.qty_after
     ORDER BY ABS(i.qty - m.qty_after) DESC')->fetchAll();

// ---- C: breaks in the movement chain ---------------------------------------
// Walked in PHP rather than SQL so it works the same on any MySQL version.
$chain = [];
$rows = db()->query(
    'SELECT m.id, m.item_id, i.sku, i.name, m.delta, m.qty_after, m.type,
            m.created_at, m.user_name, m.edited_at
     FROM movements m JOIN items i ON i.id = m.item_id
     WHERE i.active = 1
     ORDER BY m.item_id, m.id')->fetchAll();
$prevItem = null; $prevAfter = null;
foreach ($rows as $r) {
    if ((int)$r['item_id'] !== $prevItem) {          // first movement of this SKU
        $prevItem = (int)$r['item_id'];
        $prevAfter = (int)$r['qty_after'];
        continue;
    }
    $expected = $prevAfter + (int)$r['delta'];
    if ($expected !== (int)$r['qty_after']) {
        $chain[] = $r + ['expected' => $expected, 'gap' => (int)$r['qty_after'] - $expected];
    }
    $prevAfter = (int)$r['qty_after'];
}

// ---- D: how picks were spread across a SKU's shelves ------------------------
// A SKU on one shelf cannot be misrouted. On several, a pick that resolved to
// the primary when the units came off another shelf is invisible in the
// numbers and shows up only as this kind of lopsided split.
$multi = db()->query(
    'SELECT i.id, i.sku, i.name,
            (SELECT COUNT(*) FROM item_locations l WHERE l.item_id = i.id AND l.active = 1) AS n_loc
     FROM items i WHERE i.active = 1
     HAVING n_loc > 1
     ORDER BY i.name')->fetchAll();

$spread = [];
if ($multi) {
    $ids = array_column($multi, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare(
        "SELECT m.item_id,
                COALESCE(m.location_label, 'Not recorded') AS label,
                m.location_id,
                COUNT(*) AS picks, SUM(-m.delta) AS units
         FROM movements m
         WHERE m.item_id IN ($in) AND m.type = 'pick'
         GROUP BY m.item_id, m.location_id, label
         ORDER BY m.item_id, units DESC");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) $spread[(int)$r['item_id']][] = $r;

    // Current per-location stock beside it, so a shelf holding stock but never
    // picked from stands out — that is the shape of a misroute.
    $ls = db()->prepare("SELECT item_id, id, label, qty, is_primary FROM item_locations
                         WHERE item_id IN ($in) AND active = 1
                         ORDER BY item_id, is_primary DESC, sort_order, id");
    $ls->execute($ids);
    $locs = [];
    foreach ($ls->fetchAll() as $l) $locs[(int)$l['item_id']][] = $l;
}

$clean = !$driftTotals && !$driftLast && !$chain;

header_html('Stock audit', 'audit', base_url('admin/index.php'));
?>
<div class="bar"><h1>Stock audit</h1></div>
<p class="note">Read-only. Matching + and − across two shelves is a mis-scan, not missing stock.</p>

<?php if ($clean): ?>
  <p class="result ok">All good.</p>
<?php endif; ?>

<div class="section-h"><h2>Item total vs locations</h2>
  <span class="note"><?= count($driftTotals) ?> problem<?= count($driftTotals) === 1 ? '' : 's' ?></span></div>
<?php if (!$driftTotals): ?>
  <p class="hint">All match.</p>
<?php else: ?>
  <div class="scrollx"><table class="an-table">
    <tr><th>SKU</th><th>Item</th><th>Total</th><th>Locations add to</th><th>Out by</th></tr>
    <?php foreach ($driftTotals as $r): ?>
      <tr><td><?= e($r['sku']) ?></td><td><?= e($r['name']) ?></td>
          <td><?= (int)$r['total'] ?></td><td><?= (int)$r['loc_sum'] ?></td>
          <td><b><?= (int)$r['total'] - (int)$r['loc_sum'] > 0 ? '+' : '' ?><?= (int)$r['total'] - (int)$r['loc_sum'] ?></b></td></tr>
    <?php endforeach; ?>
  </table></div>
<?php endif; ?>

<div class="section-h"><h2>Unrecorded changes</h2>
  <span class="note"><?= count($driftLast) ?> problem<?= count($driftLast) === 1 ? '' : 's' ?></span></div>
<?php if (!$driftLast): ?>
  <p class="hint">All match.</p>
<?php else: ?>
  <div class="scrollx"><table class="an-table">
    <tr><th>SKU</th><th>Item</th><th>Stock now</th><th>Last record</th><th>Out by</th><th>Last change</th></tr>
    <?php foreach ($driftLast as $r): ?>
      <tr><td><?= e($r['sku']) ?></td><td><?= e($r['name']) ?></td>
          <td><?= (int)$r['total'] ?></td><td><?= (int)$r['qty_after'] ?></td>
          <td><b><?= (int)$r['total'] - (int)$r['qty_after'] ?></b></td>
          <td class="note"><?= e(substr((string)$r['created_at'], 0, 16)) ?> ·
              <?= e($r['type']) ?> · <?= e($r['user_name'] ?? '—') ?></td></tr>
    <?php endforeach; ?>
  </table></div>
<?php endif; ?>

<div class="section-h"><h2>Gaps in history</h2>
  <span class="note"><?= count($chain) ?> break<?= count($chain) === 1 ? '' : 's' ?></span></div>
<?php if (!$chain): ?>
  <p class="hint">All match.</p>
<?php else: ?>
  <div class="scrollx"><table class="an-table">
    <tr><th>When</th><th>SKU</th><th>Type</th><th>Change</th><th>Expected</th><th>Recorded</th><th>Gap</th><th>By</th></tr>
    <?php foreach (array_slice($chain, 0, 100) as $r): ?>
      <tr><td class="note"><?= e(substr((string)$r['created_at'], 0, 16)) ?></td>
          <td><?= e($r['sku']) ?></td><td><?= e($r['type']) ?></td>
          <td><?= (int)$r['delta'] > 0 ? '+' : '' ?><?= (int)$r['delta'] ?></td>
          <td><?= (int)$r['expected'] ?></td><td><?= (int)$r['qty_after'] ?></td>
          <td><b><?= (int)$r['gap'] > 0 ? '+' : '' ?><?= (int)$r['gap'] ?></b></td>
          <td class="note"><?= e($r['user_name'] ?? '—') ?><?= $r['edited_at'] ? ' · edited' : '' ?></td></tr>
    <?php endforeach; ?>
  </table></div>
<p class="note">Edited rows are expected.</p>
<?php endif; ?>

<div class="section-h"><h2>Packs by location</h2>
  <span class="note">Items in several locations</span></div>
<?php if (!$multi): ?>
  <p class="hint">All match.</p>
<?php else: ?>
  <?php foreach ($multi as $it): ?>
    <div class="card" style="margin-bottom:12px">
      <b><?= e($it['name']) ?></b> <span class="note"><?= e($it['sku']) ?></span>
      <div class="scrollx"><table class="an-table">
        <tr><th>Location</th><th>In stock</th><th>Packs</th><th>Units packed</th></tr>
        <?php
          $byLabel = [];
          foreach ($spread[(int)$it['id']] ?? [] as $s) $byLabel[$s['label']] = $s;
          foreach ($locs[(int)$it['id']] ?? [] as $l):
            $s = $byLabel[$l['label']] ?? null;
            unset($byLabel[$l['label']]);
        ?>
          <tr><td><?= e($l['label']) ?><?= (int)$l['is_primary'] ? ' <span class="note">· primary</span>' : '' ?></td>
              <td><?= (int)$l['qty'] ?></td>
              <td><?= $s ? (int)$s['picks'] : 0 ?></td>
              <td><?= $s ? (int)$s['units'] : 0 ?></td></tr>
        <?php endforeach; ?>
                <?php foreach ($byLabel as $label => $s): ?>
          <tr><td class="note"><?= e($label) ?> <span class="note">· removed</span></td>
              <td>—</td><td><?= (int)$s['picks'] ?></td><td><?= (int)$s['units'] ?></td></tr>
        <?php endforeach; ?>
      </table></div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
<?php footer_html('audit');
