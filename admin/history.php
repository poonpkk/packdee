<?php
require_once __DIR__ . '/../lib/layout.php';
$me = require_login();   // history is viewable by all users
$isAdmin = $me['role'] === 'admin';

// ---- filters from the query string ----
$fPicker = trim($_GET['picker'] ?? '');
$fSource = trim($_GET['source'] ?? '');
$fItem   = (int)($_GET['item'] ?? 0);
$fFrom   = trim($_GET['from'] ?? '');
$fTo     = trim($_GET['to'] ?? '');
$fQ      = trim($_GET['q'] ?? '');

$where = []; $params = [];
if ($fPicker !== '') { $where[] = 'COALESCE(u.name, m.user_name) = ?'; $params[] = $fPicker; }
if ($fSource !== '') { $where[] = 'm.source = ?'; $params[] = $fSource; }
if ($fItem   >   0)  { $where[] = 'm.item_id = ?'; $params[] = $fItem; }
// Range form (not DATE(created_at)) so the created_at index can be used.
if ($fFrom   !== '') { $where[] = 'm.created_at >= ?';                $params[] = $fFrom; }
if ($fTo     !== '') { $where[] = 'm.created_at < (? + INTERVAL 1 DAY)'; $params[] = $fTo; } // inclusive of the To day
if ($fQ      !== '') {
    $where[] = '(m.tracking LIKE ? OR m.note LIKE ? OR i.name LIKE ? OR i.sku LIKE ?)';
    $like = '%' . $fQ . '%'; array_push($params, $like, $like, $like, $like);
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$base = "SELECT m.*, i.sku, i.name, i.location,
                COALESCE(u.name, m.user_name) AS picker, e.name AS editor
         FROM movements m
         JOIN items i ON i.id = m.item_id
         LEFT JOIN users u ON u.id = m.user_id
         LEFT JOIN users e ON e.id = m.edited_by
         $whereSql
         ORDER BY m.created_at DESC";

// CSV export (respects the active filter).
if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare($base); $st->execute($params); $rows = $st->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="history-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // byte-order mark: Excel then reads non-English names correctly
    fputcsv($out, ['datetime','picker','location','sku','item','type','change','qty_after','source','tracking','note','slip_image','edited_by','edited_at']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['created_at'],$r['picker'],($r['location_label'] ?: $r['location']),$r['sku'],$r['name'],$r['type'],
                       $r['delta'],$r['qty_after'],$r['source'],$r['tracking'],$r['note'],$r['slip_image'],$r['editor'],$r['edited_at']]);
    }
    fclose($out); exit;
}

// ---- pagination ----
// Whitelisted so the value can be interpolated into LIMIT/OFFSET safely.
$perOpts = [50, 100];
$per  = (int)($_GET['per'] ?? 50);
if (!in_array($per, $perOpts, true)) $per = 50;

$countSql = "SELECT COUNT(*) FROM movements m
             JOIN items i ON i.id = m.item_id
             LEFT JOIN users u ON u.id = m.user_id
             $whereSql";
$cs = db()->prepare($countSql); $cs->execute($params);
$total = (int)$cs->fetchColumn();

$pages = max(1, (int)ceil($total / $per));
$page  = max(1, (int)($_GET['page'] ?? 1));
if ($page > $pages) $page = $pages;      // a filter change can shrink the result set
$offset = ($page - 1) * $per;

$st = db()->prepare($base . " LIMIT $per OFFSET $offset"); $st->execute($params); $rows = $st->fetchAll();

/** Link to another page of the same filtered view. */
$pageUrl = function (int $p) use ($fPicker, $fSource, $fItem, $fFrom, $fTo, $fQ, $per): string {
    $qs = http_build_query(array_filter([
        'q' => $fQ, 'picker' => $fPicker, 'source' => $fSource, 'item' => $fItem ?: '',
        'from' => $fFrom, 'to' => $fTo, 'per' => $per, 'page' => $p,
    ], fn($v) => $v !== '' && $v !== null));
    return base_url('admin/history.php') . ($qs ? '?' . $qs : '');
};

// dropdown data
$pickers = db()->query('SELECT DISTINCT COALESCE(u.name, m.user_name) AS p FROM movements m LEFT JOIN users u ON u.id=m.user_id WHERE COALESCE(u.name,m.user_name) IS NOT NULL ORDER BY p')->fetchAll(PDO::FETCH_COLUMN);
$srcOpts = db()->query("SELECT DISTINCT source FROM movements WHERE source IS NOT NULL AND source<>'' ORDER BY source")->fetchAll(PDO::FETCH_COLUMN);
$itemOpts = db()->query('SELECT id, name, sku FROM items ORDER BY name')->fetchAll();

$exportQs = http_build_query(array_filter(['picker'=>$fPicker,'source'=>$fSource,'item'=>$fItem ?: '','from'=>$fFrom,'to'=>$fTo,'q'=>$fQ,'export'=>'csv']));
$hasFilter = $where ? true : false;
$cols = $isAdmin ? 9 : 7;

// ---- view helpers ----
$sheetKeys = ['picker' => $fPicker, 'source' => $fSource, 'item' => $fItem ?: '', 'from' => $fFrom, 'to' => $fTo];
$activeN = count(array_filter($sheetKeys, fn($v) => $v !== '' && $v !== null));
$itemNames = [];
foreach ($itemOpts as $it) $itemNames[(int)$it['id']] = $it['name'];
/** URL of this view with some filters removed (page resets). */
$without = function (array $keys) use ($fQ, $sheetKeys, $per): string {
    $f = $sheetKeys;
    foreach ($keys as $k) $f[$k] = '';
    $qs = http_build_query(array_filter(['q' => $fQ] + $f + ['per' => $per == 50 ? '' : $per], fn($v) => $v !== '' && $v !== null));
    return base_url('admin/history.php') . ($qs ? '?' . $qs : '');
};
$resetUrl = base_url('admin/history.php') . ($fQ !== '' ? '?' . http_build_query(['q' => $fQ]) : '');
$chipList = [];
if ($fPicker !== '') $chipList[] = [['picker'], $fPicker];
if ($fSource !== '') $chipList[] = [['source'], $fSource];
if ($fItem > 0)      $chipList[] = [['item'], $itemNames[$fItem] ?? ('#' . $fItem)];
if ($fFrom !== '' && $fTo !== '') $chipList[] = [['from', 'to'], $fFrom . ' – ' . $fTo];
elseif ($fFrom !== '') $chipList[] = [['from'], 'From ' . $fFrom];
elseif ($fTo !== '')   $chipList[] = [['to'], 'To ' . $fTo];

$today = date('Y-m-d'); $yest = date('Y-m-d', strtotime('-1 day'));
$dayLabel = function (string $ts) use ($today, $yest): string {
    $d = substr($ts, 0, 10);
    if ($d === $today) return 'Today';
    if ($d === $yest) return 'Yesterday';
    return date('D j M', strtotime($d));
};
$groups = [];
foreach ($rows as $r) $groups[$dayLabel((string)$r['created_at'])][] = $r;

header_html('History', 'history', base_url('index.php'), [
    'action' => '<a class="tb-icon" href="' . e(base_url('admin/history.php?' . $exportQs)) . '" aria-label="Export CSV">' . icon('download') . '</a>',
]);
?>
<div class="bar"><h1>History</h1>
  <a class="btn hs-export" href="<?= e(base_url('admin/history.php?' . $exportQs)) ?>" aria-label="Export CSV"><?= icon('download') ?><span>Export</span></a></div>

<form class="filters hs-form" method="get" action="<?= e(base_url('admin/history.php')) ?>">
  <div class="hs-top">
    <div class="ord-q hs-q"><?= icon('search') ?><input type="search" name="q" value="<?= e($fQ) ?>"
         placeholder="Search" aria-label="Search" enterkeyhint="search"></div>
    <button type="button" id="histScanBtn" class="btn ord-iconbtn" aria-label="Scan label"><?= icon('scan') ?></button>
    <button type="button" class="btn hs-fbtn <?= $activeN ? 'on' : '' ?>" id="hsFilterBtn" aria-haspopup="dialog"><?= icon('settings') ?><span>Filters</span><?php if ($activeN): ?><b class="hs-badge"><?= $activeN ?></b><?php endif; ?></button>
  </div>
  <span class="note" id="histScanNote"></span>

  <div class="qp-scrim hidden" id="hsScrim">
    <div class="qp-sheet hs-sheet" role="dialog" aria-label="Filters">
      <h2>Filters</h2>
      <label class="hs-f">User
        <select name="picker"><option value="">All users</option>
          <?php foreach ($pickers as $p): ?><option value="<?= e($p) ?>" <?= $fPicker===$p?'selected':'' ?>><?= e($p) ?></option><?php endforeach; ?>
        </select></label>
      <label class="hs-f">Source
        <select name="source"><option value="">All sources</option>
          <?php foreach ($srcOpts as $s): ?><option value="<?= e($s) ?>" <?= $fSource===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?>
        </select></label>
      <label class="hs-f">Item
        <select name="item"><option value="">All items</option>
          <?php foreach ($itemOpts as $it): ?><option value="<?= (int)$it['id'] ?>" <?= $fItem===(int)$it['id']?'selected':'' ?>><?= e($it['name']) ?></option><?php endforeach; ?>
        </select></label>
      <div class="hs-dates">
        <label class="hs-f">From <input type="date" name="from" value="<?= e($fFrom) ?>"></label>
        <label class="hs-f">To <input type="date" name="to" value="<?= e($fTo) ?>"></label>
      </div>
      <label class="hs-f">Per page
        <select name="per">
          <?php foreach ($perOpts as $o): ?><option value="<?= $o ?>" <?= $per === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?>
        </select></label>
      <div class="hs-actions">
        <a class="btn" href="<?= e($resetUrl) ?>">Reset</a>
        <button class="btn primary" type="submit">Apply</button>
      </div>
    </div>
  </div>
</form>
<div id="histReader" class="hidden"></div>

<?php if ($chipList): ?>
<div class="hs-chips">
  <?php foreach ($chipList as [$keys, $label]): ?>
    <a class="hs-fchip" href="<?= e($without($keys)) ?>" aria-label="Remove filter <?= e($label) ?>"><?= e($label) ?> <?= icon('x') ?></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="hs-list">
<?php foreach ($groups as $day => $list): ?>
  <div class="hs-day"><?= e($day) ?></div>
  <div class="hs-group">
  <?php foreach ($list as $r):
    $move = $r['type'] === 'move'; $d = (int)$r['delta']; $neg = $d < 0;
    $tc = $move ? ['t-move','move'] : ($r['type'] === 'pick' ? ['t-pack','pack'] : ($neg ? ['t-remove','minus'] : ['t-add','plus']));
    $loc = $r['location_label'] ?: $r['location'];
    $sign = $d > 0 ? '+' : ($neg ? '−' : ''); ?>
    <div class="hs-row">
      <span class="dot <?= $tc[0] ?>"><?= icon($tc[1]) ?></span>
      <div class="hs-t">
        <b><?php if ($isAdmin): ?><a class="hs-go" href="<?= e(base_url('admin/movement_edit.php?id=' . $r['id'])) ?>"><?php endif; ?><span class="sc-dot"<?= item_style((int)$r['item_id']) ?>></span> <?= e($r['name']) ?><?php if ($isAdmin): ?></a><?php endif; ?></b>
        <small class="hs-meta"><span class="hs-loc"><?= e($loc) ?></span> · <?= e($r['picker']) ?> · <?= e(substr((string)$r['created_at'], 11, 5)) ?><?= $r['source'] ? ' · ' . e($r['source']) : '' ?></small>
        <?php if ($r['tracking'] || !empty($r['slip_image']) || $r['note']): ?>
          <small class="hs-trk"><?= $r['tracking'] ? '<span class="mono">' . e($r['tracking']) . '</span>' : '' ?>
          <?php if (!empty($r['slip_image'])): ?><a class="hs-lbl" href="<?= e(base_url($r['slip_image'])) ?>" target="_blank"><?= icon('image') ?> Label</a><?php endif; ?>
          <?php if ($r['note']): ?><span class="hs-note"><?= e(note_label($r['note'])) ?></span><?php endif; ?></small>
        <?php endif; ?>
      </div>
      <div class="hs-qty <?= $move || $r['type'] === 'pick' ? '' : ($neg ? 'neg' : 'pos') ?>">
        <b><?= $sign ?><?= abs($d) ?></b>
        <?php if (!$move): ?><small><?= (int)$r['qty_after'] ?> left</small><?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
<?php endforeach; ?>
<?php if (!$rows): ?><p class="hint">No results.</p><?php endif; ?>
</div>

<div class="tablewrap hs-table">
<table class="grid">
  <thead><tr>
    <th>When</th><th>User</th><th>Item</th><th>Change</th><th>Source</th><th>Tracking</th><th>Notes</th>
    <?php if ($isAdmin): ?><th>Edited</th><th></th><?php endif; ?>
  </tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="small"><?= e($r['created_at']) ?></td>
      <td><?= e($r['picker']) ?></td>
      <td><?= e($r['name']) ?><br><span class="mono small"><?= e($r['location_label'] ?: $r['location']) ?></span></td>
      <?php if ($r['type'] === 'move'): ?>
      <td><?= $r['delta'] > 0 ? '+' : '' ?><?= (int)$r['delta'] ?>
        <span class="small">moved</span></td>
      <?php else: ?>
      <td class="<?= $r['delta'] < 0 ? 'low' : 'ok-t' ?>"><?= $r['delta'] > 0 ? '+' : '' ?><?= (int)$r['delta'] ?>
        <span class="small"><?= e($r['type']) ?> · <?= (int)$r['qty_after'] ?> left</span></td>
      <?php endif; ?>
      <td><?= $r['source'] ? e($r['source']) : '—' ?></td>
      <td class="mono small">
        <?= $r['tracking'] ? e($r['tracking']) : '' ?>
        <?php if (!empty($r['slip_image'])): ?><a href="<?= e(base_url($r['slip_image'])) ?>" target="_blank"><?= icon('image') ?> Label</a><?php endif; ?>
      </td>
      <td class="small"><?= $r['note'] ? e(note_label($r['note'])) : '' ?></td>
      <?php if ($isAdmin): ?>
        <td class="small"><?= $r['edited_at'] ? e($r['editor']) . '<br>' . e($r['edited_at']) : '—' ?></td>
        <td class="actions"><a href="<?= e(base_url('admin/movement_edit.php?id=' . $r['id'])) ?>">Edit</a></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="<?= $cols ?>">No results.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<div class="pager">
  <span class="pinfo">
    <?php if ($total): ?>
      <?= number_format($offset + 1) ?>–<?= number_format(min($offset + $per, $total)) ?>
      of <?= number_format($total) ?>
    <?php else: ?>
      No results.
    <?php endif; ?>
  </span>
  <?php if ($pages > 1): ?>
    <span class="pnav">
      <?php if ($page > 1): ?>
        <a class="btn ghost" href="<?= e($pageUrl(1)) ?>">First</a>
        <a class="btn ghost" href="<?= e($pageUrl($page - 1)) ?>"><?= icon("back") ?> Prev</a>
      <?php endif; ?>
      <span class="ppos">Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?>
        <a class="btn ghost" href="<?= e($pageUrl($page + 1)) ?>">Next <?= icon("chevron") ?></a>
        <a class="btn ghost" href="<?= e($pageUrl($pages)) ?>">Last</a>
      <?php endif; ?>
    </span>
  <?php endif; ?>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<script src="<?= e(asset_url('assets/histscan.js')) ?>"></script>
<?php footer_html('history');
