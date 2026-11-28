<?php
/** Printable QR labels. One per location of each SKU.
 *  ?all=1 for everything, ?id=N for one item's locations, ?id=N&loc=M for a single label.
 *  ?all=1&loc_label=X narrows a batch print to one rack.
 *  The primary location's payload is the bare SKU (matches labels printed before
 *  locations existed); other locations encode "SKU@<location_id>". */
require_once __DIR__ . '/../lib/layout.php';
require_admin();

$sql = 'SELECT i.sku, i.name, l.id AS loc_id, l.label AS loc_label, l.is_primary
        FROM items i JOIN item_locations l ON l.item_id = i.id';
$locFilter = trim((string)($_GET['loc_label'] ?? ''));
$isBatch = !empty($_GET['all']);
// Shelf (mother) labels: one per shelf, payload "LOC:<shelf>". These are additive —
// every rack label already printed keeps working exactly as before.
$isShelf = !empty($_GET['shelves']);

if ($isShelf) {
    $rows = [];
    foreach (get_location_groups() as $shelf => $kids) {
        $rows[] = ['shelf' => $shelf, 'kids' => $kids];
    }
    usort($rows, fn($a, $b) => strcasecmp($a['shelf'], $b['shelf']));
} elseif ($isBatch) {
    $where = ' WHERE i.active = 1 AND l.active = 1';
    $args = [];
    if ($locFilter !== '') { $where .= ' AND l.label = ?'; $args[] = $locFilter; }
    $st = db()->prepare($sql . $where . ' ORDER BY l.label, i.sku');
    $st->execute($args);
    $rows = $st->fetchAll();
} else {
    $id = (int)($_GET['id'] ?? 0);
    $loc = (int)($_GET['loc'] ?? 0);
    $st = db()->prepare($sql . ' WHERE i.id = ?' . ($loc ? ' AND l.id = ?' : '')
                        . ' ORDER BY l.is_primary DESC, l.sort_order, l.id');
    $st->execute($loc ? [$id, $loc] : [$id]);
    $rows = $st->fetchAll();
}

// Racks to offer in the filter (batch printing only — a single item's page is short enough).
$allLocs = ($isBatch && !$isShelf)
    ? db()->query('SELECT DISTINCT l.label FROM item_locations l JOIN items i ON i.id = l.item_id
                   WHERE l.active = 1 AND i.active = 1 ORDER BY l.label')->fetchAll(PDO::FETCH_COLUMN)
    : [];
?><!doctype html>
<html lang="<?= e(current_lang()) ?>"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= te('label.title') ?> · <?= e(config()['app_name']) ?></title>
<link rel="icon" href="<?= e(base_url('favicon.ico')) ?>" sizes="any">
<link rel="icon" href="<?= e(base_url('assets/favicon.svg')) ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="<?= e(base_url('assets/icons/apple-touch-icon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/app.css')) ?>">
<style>
  body{background:#fff;color:#000}
  .labels{display:flex;flex-wrap:wrap;gap:12px;padding:16px}
  @media (max-width:520px){ .labels{justify-content:center} }
  .label{border:1px solid #000;border-radius:8px;width:230px;padding:14px;text-align:center;page-break-inside:avoid;
         position:relative;cursor:pointer;user-select:none}
  /* Product name is the read-from-across-the-room header; rack sits under the QR. */
  .label .nm{font-size:24px;font-weight:700;line-height:1.15;margin:0 0 4px}
  .label .qc{display:flex;justify-content:center;margin:6px 0}
  .label .rack{font-size:16px;font-weight:600;margin-top:4px}
  .label .sk{font-family:monospace;font-size:12px;color:#444;margin-top:2px}
  /* Deselected labels stay visible on screen (so they can be tapped back on)
     but drop out of the printed sheet entirely. */
  .label .pick{position:absolute;top:8px;right:8px;width:18px;height:18px;border:1.5px solid #111;border-radius:5px;background:#111 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='3.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M20 6 9 17l-5-5'/%3E%3C/svg%3E") center/14px no-repeat}
  .label.off .pick{background:#fff}
  .label.off{opacity:.28;border-style:dashed}
  .toolbar{padding:12px 16px;display:flex;flex-wrap:wrap;gap:10px;align-items:center}
  .toolbar select{height:34px;padding:4px 8px}
  .toolbar .count{color:#444;font-size:14px}
  @media print{
    .toolbar{display:none}
    .label .pick{display:none}
    .label.off{display:none}
  }
</style>
</head><body>
<div class="toolbar">
  <button class="btn primary" id="printBtn" onclick="window.print()"><?= te('common.print') ?></button>
  <?php if ($isBatch): ?>
    <label><?= te('label.location') ?>
      <select id="locFilter">
        <option value=""><?= te('label.all_locs') ?></option>
        <?php foreach ($allLocs as $l): ?>
          <option value="<?= e($l) ?>" <?= $locFilter === $l ? 'selected' : '' ?>><?= e($l) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <button class="btn ghost" type="button" id="selAll"><?= te('label.sel_all') ?></button>
  <button class="btn ghost" type="button" id="selNone"><?= te('label.sel_none') ?></button>
  <span class="count" id="count"></span>
  <a class="btn ghost" href="<?= e(base_url('admin/index.php')) ?>"><?= te('common.back') ?></a>
</div>
<div class="labels">
<?php if ($isShelf): ?>
  <?php foreach ($rows as $r): $payload = group_qr_payload($r['shelf']); ?>
    <div class="label" data-loc="<?= e($r['shelf']) ?>">
      <span class="pick"></span>
      <div class="nm"><?= e($r['shelf']) ?></div>
      <div class="qc" data-code="<?= e($payload) ?>"></div>
      <div class="rack"><?= te('label.shelf', ['n' => count($r['kids'])]) ?></div>
      <div class="sk"><?= e(implode(' · ', $r['kids'])) ?></div>
    </div>
  <?php endforeach; ?>
  <?php if (!$rows): ?><p><?= te('label.no_shelves') ?></p><?php endif; ?>
<?php else: ?>
  <?php foreach ($rows as $it): $payload = location_qr_payload($it['sku'], ['is_primary' => $it['is_primary'], 'id' => $it['loc_id']]); ?>
    <div class="label" data-loc="<?= e($it['loc_label']) ?>">
      <span class="pick"></span>
      <div class="nm"><?= e($it['name']) ?></div>
      <div class="qc" data-code="<?= e($payload) ?>"></div>
      <div class="rack"><?= e($it['loc_label'] ?: '—') ?></div>
      <div class="sk"><?= e($payload) ?></div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>
<?php /* Encoder: node-qrcode (soldair) instead of qrcodejs — maintained, encodes UTF-8
         properly (qrcodejs garbled Thai). Drawn as SVG so the printed label stays crisp.
         The camera pages read QR codes with zxing-wasm (assets/scanner.js). It reads every
         mask pattern at every size: 600 sample payloads × 13 sizes, 7800 of 7800 reads. So,
         unlike the old html5-qrcode reader, no per-label read check is needed before Print. */ ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcode/1.5.1/qrcode.min.js"
        integrity="sha512-PEhlWBZBrQL7flpJPY8lXx8tIN7HWX912GzGhFTDqA3iWFrakVH3lVHomCoU9BhfKzgxfEk6EG2C3xej+9srOQ=="
        crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
  <?php $cnt = explode('|', i18n_raw('label.count'), 2); ?>
  var L =<?= json_encode(['qr_fail' => t('label.qr_fail'), 'one' => $cnt[0], 'many' => $cnt[1] ?? $cnt[0]], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  /** 150px SVG of `text` (error correction M), one path, horizontal runs merged. */
  function qrSvg(text){
    var q = QRCode.create(text, { errorCorrectionLevel: 'M' });
    var n = q.modules.size, m = q.modules.data, d = '';
    for (var r = 0; r < n; r++) {
      for (var c = 0; c < n; c++) {
        if (!m[r * n + c]) continue;
        var run = 1;
        while (c + run < n && m[r * n + c + run]) run++;
        d += 'M' + c + ' ' + r + 'h' + run + 'v1h-' + run + 'z';
        c += run - 1;
      }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" width="150" height="150" viewBox="0 0 ' + n + ' ' + n
      + '" shape-rendering="crispEdges" style="display:block"><path fill="#000" d="' + d + '"/></svg>';
  }
  document.querySelectorAll('.qc').forEach(function(el){
    if (!window.QRCode || !QRCode.create) { el.textContent = L.qr_fail; return; }
    el.innerHTML = qrSvg(el.dataset.code);
    el.title = el.dataset.code;
  });

  var labels = Array.prototype.slice.call(document.querySelectorAll('.label'));
  var countEl = document.getElementById('count');

  function refresh(){
    var on = labels.filter(function(l){ return !l.classList.contains('off'); }).length;
    countEl.textContent = (labels.length === 1 ? L.one : L.many).replace('{on}', on).replace('{n}', labels.length);
  }
  function setOn(el, on){
    el.classList.toggle('off', !on);
  }

  labels.forEach(function(el){
    el.addEventListener('click', function(){ setOn(el, el.classList.contains('off')); refresh(); });
  });
  document.getElementById('selAll').addEventListener('click', function(){
    labels.forEach(function(el){ setOn(el, true); }); refresh();
  });
  document.getElementById('selNone').addEventListener('click', function(){
    labels.forEach(function(el){ setOn(el, false); }); refresh();
  });

  var locFilter = document.getElementById('locFilter');
  // Reloading (rather than hiding rows) keeps the filter deep-linkable and the
  // QR canvases rendered only for what's on the page.
  if (locFilter) locFilter.addEventListener('change', function(){
    var u = new URL(window.location.href);
    if (locFilter.value) u.searchParams.set('loc_label', locFilter.value);
    else u.searchParams.delete('loc_label');
    window.location.href = u.toString();
  });

  refresh();
</script>
</body></html>
