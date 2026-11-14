<?php
/**
 * Home: start packing (today, with yesterday for comparison), do the packing
 * racks need topping up, how much stock is left per item, and the last few
 * things that happened. The per-location breakdown lives on Inventory.
 */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/orders.php';
$u = require_login();


$today = todays_pack_counts();
$bay   = bay_location_for_items();
$racks = [];
foreach (db()->query('SELECT id, name FROM items WHERE active = 1 ORDER BY name')->fetchAll() as $it) {
    $loc = $bay[(int)$it['id']] ?? null;
    if ($loc && $loc['is_bay']) $racks[] = ['id' => (int)$it['id'], 'name' => $it['name'], 'label' => $loc['label'], 'qty' => (int)$loc['qty']];
}
$rackMax = max(40, ...array_map(fn($r) => $r['qty'], $racks ?: [['qty' => 0]]));
$yesterday = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status = 'packed'
                                AND packed_at >= CURDATE() - INTERVAL 1 DAY AND packed_at < CURDATE()")->fetchColumn();
$stock = db()->query('SELECT id, name, qty, min_qty FROM items WHERE active = 1 ORDER BY name')->fetchAll();
$stockTotal = array_sum(array_map(fn($s) => max(0, (int)$s['qty']), $stock));
$stockMax   = max(1, ...array_map(fn($s) => (int)$s['qty'], $stock ?: [['qty' => 0]]));

// A move is two rows; show it once, by its receiving half.
$recent = db()->query(
    "SELECT m.*, i.name, i.location, COALESCE(usr.name, m.user_name) AS picker
     FROM movements m JOIN items i ON i.id=m.item_id
     LEFT JOIN users usr ON usr.id=m.user_id
     WHERE NOT (m.type = 'move' AND m.delta < 0)
     ORDER BY m.created_at DESC, m.id DESC LIMIT 3")->fetchAll();

header_html('Home', 'home');
?>
<a class="hm-hero" href="<?= e(base_url('pack.php')) ?>">
  <span class="hm-hero-t">
    <small>Today</small>
    <span class="hm-big"><b><?= (int)$today['parcels'] ?></b> <em>parcel<?= $today['parcels'] === 1 ? '' : 's' ?></em></span>
    <span class="hm-sub"><?= (int)$today['units'] ?> unit<?= $today['units'] === 1 ? '' : 's' ?> · Yesterday <?= $yesterday ?></span>
  </span>
  <span class="hm-packbtn"><?= icon('pack') ?> Pack</span>
</a>

<div class="hm-pair">
<div class="card hm-racks">
  <div class="hm-h"><b>Packing racks</b>
    <a class="btn sm" href="<?= e(base_url('refill.php')) ?>"><?= icon('move') ?> Refill</a></div>
  <?php if (!$stock): // a new, empty shop: items come first, racks are set up after ?>
    <p class="note" style="margin:0">No items yet.
      <?php if ($u['role'] === 'admin'): ?><a href="<?= e(base_url('admin/item_edit.php')) ?>">Add one in Inventory</a>.<?php endif; ?></p>
  <?php elseif (!$racks): ?>
    <p class="note" style="margin:0">No packing racks.
      <?php if ($u['role'] === 'admin'): ?><a href="<?= e(base_url('admin/settings.php')) ?>">Set them up in Settings</a>.<?php endif; ?></p>
  <?php endif; ?>
  <div class="hm-rings<?= count($racks) > 3 ? ' many' : '' ?>">
  <?php foreach ($racks as $r): $low = $r['qty'] < RACK_LOW; $pct = min(100, round($r['qty'] / $rackMax * 100)); ?>
    <a class="hm-ring<?= $low ? ' low' : '' ?>"<?= item_style((int)$r['id']) ?> href="<?= e(base_url('refill.php')) ?>">
      <span class="g">
        <svg viewBox="0 0 64 64" aria-hidden="true"><circle class="tr" cx="32" cy="32" r="27" pathLength="100"/><?php if ($pct > 0): ?><circle class="fg" cx="32" cy="32" r="27" pathLength="100" stroke-dasharray="<?= $pct ?> 100"/><?php endif; ?></svg>
        <b><?= $r['qty'] ?></b>
        <?php if ($low): ?><span class="hm-low">Low</span><?php endif; ?>
      </span>
      <span class="n"><?= e($r['name']) ?></span>
    </a>
  <?php endforeach; ?>
  </div>
</div>

<?php if ($stock): $isAdmin = $u['role'] === 'admin'; ?>
<div class="card hm-stock">
  <div class="hm-h"><b>Stock</b>
    <span class="hm-total"><b><?= number_format($stockTotal) ?></b> units</span></div>
  <ul class="hm-sl">
  <?php foreach ($stock as $s): $q = (int)$s['qty']; $low = $q <= (int)$s['min_qty']; /* total low only; racks have their rings */ ?>
    <li<?= item_style((int)$s['id']) ?><?= $low ? ' class="low"' : '' ?>>
      <span class="n"><span class="sc-dot"></span><?= e($s['name']) ?></span>
      <span class="hm-mini"><i style="width:<?= max(2, round(max(0, $q) / $stockMax * 100)) ?>%"></i></span>
      <b><?= number_format($q) ?></b>
      <?php if ($low): ?><span class="hm-low">Low</span><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <?php if ($isAdmin): ?>
    <a class="hm-stock-all" href="<?= e(base_url('admin/index.php')) ?>">By location <?= icon('chevron') ?></a>
  <?php endif; ?>
</div>
<?php endif; ?>
</div>

<div class="hm-h hm-acth"><b>Activity</b><a href="<?= e(base_url('admin/history.php')) ?>">All <?= icon('chevron') ?></a></div>
<div class="activity hm-recent">
  <?php foreach ($recent as $r):
        $neg  = $r['delta'] < 0;
        $move = $r['type'] === 'move';
        $here = $r['location_label'] ?: $r['location'];
        $undo = false; $extra = '';
        if ($move) {
            // The receiving half's note is "← <from>[ · <note>]".
            $parts = explode(' · ', preg_replace('/^←\s*/u', '', (string)$r['note']), 2);
            $extra = $parts[1] ?? '';
            if (preg_match('/^Undo of move #\d+$/', $extra)) { $undo = true; $extra = ''; }
            $where = $parts[0] . ' → ' . $here;
        } else {
            $where = $here;
        }
        $tc = $move ? ['t-move','move','Moved'] : ($r['type'] === 'pick' ? ['t-pack','pack','Packed'] : ($neg ? ['t-remove','minus','Removed'] : ['t-add','plus','Added']));
        $amt = $move ? (string)abs((int)$r['delta']) : ($neg ? '−' . abs((int)$r['delta']) : '+' . (int)$r['delta']);
        $cls = $move || $r['type'] === 'pick' ? 'out' : ($neg ? 'neg' : 'pos'); ?>
    <div class="row">
      <span class="dot <?= $tc[0] ?>" title="<?= $tc[2] ?>"><?= icon($tc[1]) ?></span>
      <div class="t"><span class="hm-what"><?= e($r['name']) ?><?php if ($undo): ?> <span class="hm-undo">Undo</span><?php endif; ?></span>
        <small><?= $tc[2] ?> · <?= e($where) ?> · <?= e($r['picker']) ?><?= $extra !== '' ? ' · ' . e($extra) : '' ?></small></div>
      <span class="hm-r">
        <span class="amt <?= $cls ?>"><?= $amt ?></span>
        <time><?= e(substr((string)$r['created_at'], 11, 5)) ?></time>
      </span>
    </div>
  <?php endforeach; ?>
  <?php if (!$recent): ?><div class="row"><div class="t">Nothing yet.</div></div><?php endif; ?>
</div>
<?php footer_html('home');
