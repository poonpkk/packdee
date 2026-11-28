<?php
require_once __DIR__ . '/../lib/layout.php';
require_admin();

// Sort is a saved per-user preference. The value only ever picks a clause from this
// fixed list — it never reaches SQL as text.
$skuSort  = view_choice('sku_sort', ['rack', 'low', 'name', 'sku', 'qty'], 'rack');
$orderBy  = [
    'rack' => 'i.location, i.sku',
    'low'  => '(i.qty <= i.min_qty) DESC, i.qty, i.name',
    'name' => 'i.name',
    'sku'  => 'i.sku',
    'qty'  => 'i.qty DESC, i.name',
][$skuSort];
$compact  = view_choice('compact_rows', ['0', '1'], '0') === '1';

$items    = db()->query('SELECT i.*, (SELECT COUNT(*) FROM item_locations l WHERE l.item_id = i.id AND l.active = 1) AS loc_count
                         FROM items i ORDER BY i.active DESC, ' . $orderBy)->fetchAll();
$active   = array_filter($items, fn($i) => $i['active']);
$totalQty = array_sum(array_map(fn($i) => (int)$i['qty'], $active));
$lowIds   = low_stock_item_ids();
$lowCount = count($lowIds);
if ($skuSort === 'low') {
    usort($items, fn($a, $b) => [!$a['active'], !isset($lowIds[(int)$a['id']]), (int)$a['qty'], $a['name']]
                            <=> [!$b['active'], !isset($lowIds[(int)$b['id']]), (int)$b['qty'], $b['name']]);
}

// With a SKU spread over several racks/boxes, the item total alone hides where
// the stock actually sits — so break it down both ways.
$locSort    = view_choice('loc_sort', ['units', 'low', 'name'], 'units');
$arr        = arrange_locations(get_location_totals(), $locSort);
$locRows    = $arr['visible'];
$locsByItem = get_locations_by_item();
$locMax     = $locRows ? max(array_map(fn($l) => (int)$l['units'], $locRows)) : 0;
$bayLabels  = get_packing_bay_labels();
$bayName    = get_packing_bay_name();

/** Unit as shown: the default "pcs" reads ชิ้น in Thai; English adds an s when needed. */

header_html(t('items.title'), 'items', base_url('menu.php'));
?>
<div class="bar">
  <h1><?= te('items.title') ?></h1>
</div>

<div class="statbar inv-stats">
  <div class="s"><small><?= te('items.stat_items') ?></small><b><?= count($active) ?></b></div>
  <div class="s"><small><?= te('items.stat_stock') ?></small><b><?= number_format($totalQty) ?></b></div>
  <div class="s<?= $lowCount ? ' warn' : '' ?>"><small><?= te('items.stat_low') ?></small><b><?= $lowCount ?></b></div>
  <a class="btn primary inv-new" href="<?= e(base_url('admin/item_edit.php')) ?>"><?= icon('plus') ?> <?= te('items.new') ?></a>
</div>

<?php if ($locRows || $arr['hidden_count']): ?>
<div class="section-h"><h2><?= te('items.by_loc') ?></h2>
  <form method="get" class="viewctl"><select name="loc_sort" onchange="this.form.submit()">
    <option value="units" <?= $locSort === 'units' ? 'selected' : '' ?>><?= te('items.sort_units') ?></option>
    <option value="low"   <?= $locSort === 'low'   ? 'selected' : '' ?>><?= te('items.sort_lowest') ?></option>
    <option value="name"  <?= $locSort === 'name'  ? 'selected' : '' ?>><?= te('items.sort_az') ?></option>
  </select><noscript><button class="btn ghost tiny" type="submit"><?= te('items.sort') ?></button></noscript></form>
</div>
<div class="loclist">
  <?php foreach ($locRows as $l): $q = (int)$l['units'];
        $isBay = row_is_bay($l, $bayLabels);
        $isPin = in_array($l['label'], $arr['pinned'], true);
        $kids  = $l['children'] ?? []; ?>
    <div class="locrow <?= $isBay ? 'bay' : '' ?><?= $isBay && $q < RACK_LOW ? ' low' : '' ?><?= $isPin ? ' pinned' : '' ?>">
      <div class="loc-h">
        <span class="loc-name"><?= $isPin ? '<span class="pin-mark" title="' . te('items.pinned') . '">' . icon('pin') . '</span> ' : '' ?><?= e($l['label']) ?>
          <?= $isBay ? '<span class="loc-tag">' . e($bayName ?? t('items.packing')) . '</span>' : '' ?></span>
        <span class="loc-qty"><?= $isBay && $q < RACK_LOW ? '<span class="lowtag">' . te('status.low') . '</span> ' : '' ?><?= number_format($q) ?></span>
      </div>
      <div class="loc-bar"><i style="width:<?= $locMax > 0 ? round($q / $locMax * 100) : 0 ?>%"></i></div>
      <div class="loc-sub"><?= te('items.loc_items', ['n' => (int)$l['skus']]) ?>
        · <?= $totalQty > 0 ? round($q / $totalQty * 100) : 0 ?>%</div>
      <?php if ($kids): ?>
        <details class="loc-kids">
          <summary><?= te('items.levels', ['n' => count($kids)]) ?></summary>
          <?php foreach ($kids as $k): ?>
            <div class="kidrow"><span><?= e($k['label']) ?></span><b><?= number_format((int)$k['units']) ?></b></div>
          <?php endforeach; ?>
        </details>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ($arr['hidden_count']): ?>
    <div class="lochidden"><?= te('items.hidden', ['units' => number_format($arr['hidden_units']), 'n' => $arr['hidden_count']]) ?>
      · <a href="<?= e(base_url('admin/settings.php')) ?>"><?= te('items.manage') ?></a>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="section-h"><h2><?= te('items.all') ?></h2>
  <form method="get" class="viewctl">
    <input type="hidden" name="loc_sort" value="<?= e($locSort) ?>">
    <select name="sku_sort" onchange="this.form.submit()">
      <option value="rack" <?= $skuSort === 'rack' ? 'selected' : '' ?>><?= te('items.sort_rack') ?></option>
      <option value="low"  <?= $skuSort === 'low'  ? 'selected' : '' ?>><?= te('items.sort_low') ?></option>
      <option value="name" <?= $skuSort === 'name' ? 'selected' : '' ?>><?= te('items.sort_name') ?></option>
      <option value="sku"  <?= $skuSort === 'sku'  ? 'selected' : '' ?>><?= te('items.sort_sku') ?></option>
      <option value="qty"  <?= $skuSort === 'qty'  ? 'selected' : '' ?>><?= te('items.sort_qty') ?></option>
    </select>
    <select name="compact_rows" onchange="this.form.submit()">
      <option value="0" <?= $compact ? '' : 'selected' ?>><?= te('items.detailed') ?></option>
      <option value="1" <?= $compact ? 'selected' : '' ?>><?= te('items.compact') ?></option>
    </select>
    <noscript><button class="btn ghost tiny" type="submit"><?= te('items.apply') ?></button></noscript>
  </form>
</div>
<div class="list">
  <?php foreach ($items as $it): $low = isset($lowIds[(int)$it['id']]); $totLow = $it['qty'] <= $it['min_qty']; ?>
    <?php $thumb = item_img_url($it['image_path'] ?? null); ?>
    <a class="itemrow <?= $it['active'] ? '' : 'off' ?>" href="<?= e(base_url('admin/item_edit.php?id=' . $it['id'])) ?>">
      <span class="thumb"<?= $thumb ? ' style="background-image:url('.e($thumb).')"' : '' ?>><?= $thumb ? '' : icon('box') ?></span>
      <span class="meta">
        <span class="sku"><?= e($it['sku']) ?></span>
        <div class="nm"><?= e($it['name']) ?></div>
        <span class="sub">
          <strong class="<?= $totLow ? 'low' : '' ?>"><?= te('items.total', ['qty' => number_format((int)$it['qty']) . ' ' . unit_label((string)$it['unit'], (int)$it['qty'])]) ?></strong>
          <?= $low ? '<span class="lowtag">' . te('status.low') . '</span>' : '' ?>
        </span>
        <?php $locs = $locsByItem[(int)$it['id']] ?? []; ?>
        <?php if ($compact): /* chips hidden by choice — say nothing at all */ ?>
        <?php elseif ($locs): ?>
          <span class="locchips">
            <?php foreach ($locs as $l): ?>
              <?php $isBay = in_array($l['label'], $bayLabels, true); ?>
              <span class="chip <?= (int)$l['qty'] === 0 ? 'zero' : '' ?><?= $isBay ? ' bay' : '' ?><?= $isBay && (int)$l['qty'] < RACK_LOW ? ' low' : '' ?>">
                <?= e($l['label']) ?> <b><?= number_format((int)$l['qty']) ?></b></span>
            <?php endforeach; ?>
          </span>
        <?php else: ?>
          <span class="sub small"><?= te('items.no_locs') ?></span>
        <?php endif; ?>
      </span>
      <span class="go"><?= icon('chevron') ?></span>
    </a>
  <?php endforeach; ?>
  <?php if (!$items): ?><div class="itemrow"><span class="meta"><?= te('items.empty') ?></span></div><?php endif; ?>
</div>

<div class="section-h"><h2><?= te('items.tools') ?></h2></div>
<div class="menu">
  <a href="<?= e(base_url('refill.php')) ?>"><span class="ic"><?= icon('move') ?></span><?= te('nav.refill') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/audit.php')) ?>"><span class="ic"><?= icon('scale') ?></span><?= te('items.audit') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/adjust.php')) ?>"><span class="ic"><?= icon('adjust') ?></span><?= te('items.adjust') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/label.php?all=1')) ?>"><span class="ic"><?= icon('printer') ?></span><?= te('items.print') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/items_csv.php?action=export')) ?>"><span class="ic"><?= icon('download') ?></span><?= te('items.export') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/items_csv.php?action=template')) ?>"><span class="ic"><?= icon('file') ?></span><?= te('items.template') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/items_csv.php')) ?>"><span class="ic"><?= icon('upload') ?></span><?= te('items.import') ?><span class="go"><?= icon('chevron') ?></span></a>
</div>

<?php footer_html('items');
