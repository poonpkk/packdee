<?php
/** Items CSV: export current items, download a blank template, or import/upsert. */
require_once __DIR__ . '/../lib/layout.php';
$me = require_admin();

$COLS = ['sku','name','category','unit','location','qty','min_qty','presets','active'];
$action = $_GET['action'] ?? '';

/* ---- Export current items ---- */
if ($action === 'export') {
    $rows = db()->query('SELECT ' . implode(',', $COLS) . ' FROM items ORDER BY location, sku')->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="items-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // byte-order mark: Excel then reads non-English names correctly
    fputcsv($out, $COLS);
    foreach ($rows as $r) { fputcsv($out, array_map(fn($c) => $r[$c], $COLS)); }
    fclose($out);
    exit;
}

/* ---- Blank template with one example row ---- */
if ($action === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="items-template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $COLS);
    fputcsv($out, ['TEE-RED-M', 'Red Tee M', 'T-shirts', 'pcs', 'Rack-A6', 20, 10, '1,2,3,5', 1]);
    fclose($out);
    exit;
}

/* ---- Import / upsert by SKU ---- */
$report = null; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? null)) {
        $err = t('item.err_expired');
    } elseif (empty($_FILES['csv']['tmp_name']) || !is_uploaded_file($_FILES['csv']['tmp_name'])) {
        $err = t('csv.err_file');
    } else {
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        $header = fgetcsv($fh);
        if (!$header) { $err = t('csv.err_empty'); }
        else {
            // Excel's "CSV UTF-8" starts the file with a byte-order mark; drop it or "sku" isn't found.
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
            $map = array_flip(array_map(fn($h) => strtolower(trim((string)$h)), $header));
            if (!isset($map['sku'], $map['name'])) {
                $err = t('csv.err_cols');
            } else {
                $get = fn($r, $k, $d = '') => isset($map[$k], $r[$map[$k]]) ? trim($r[$map[$k]]) : $d;
                $find   = db()->prepare('SELECT id, qty FROM items WHERE sku = ?');
                $insert = db()->prepare('INSERT INTO items (sku,name,category,unit,location,qty,min_qty,presets,active) VALUES (?,?,?,?,?,?,?,?,?)');
                $update = db()->prepare('UPDATE items SET name=?,category=?,unit=?,location=?,qty=?,min_qty=?,presets=?,active=? WHERE id=?');
                $added = $skipped = $line = 0;
                while (($r = fgetcsv($fh)) !== false) {
                    $line++;
                    $sku = $get($r, 'sku'); $name = $get($r, 'name');
                    if ($sku === '' || $name === '') { $skipped++; continue; }
                    $presets = preg_replace('/[^0-9,]/', '', $get($r, 'presets', '1,5,10,25')) ?: '1,5,10,25';
                    $activeV = strtolower($get($r, 'active', '1'));
                    $activeV = in_array($activeV, ['0','no','false','inactive'], true) ? 0 : 1;
                    $qty   = max(0, (int)$get($r,'qty',0));
                    $cat   = $get($r,'category');
                    $unit  = $get($r,'unit','pcs') ?: 'pcs';
                    $loc   = $get($r,'location');
                    $minq  = max(0,(int)$get($r,'min_qty',0));
                    try {
                        $find->execute([$sku]);
                        $existing = $find->fetch();
                        if ($existing) {
                            // The CSV qty adjusts the PRIMARY location only — it can't
                            // pull the total below what the other locations hold.
                            $itemId = (int)$existing['id'];
                            $oldQty = (int)$existing['qty'];
                            $pl = db()->prepare('SELECT id, label, qty FROM item_locations WHERE item_id = ? AND is_primary = 1');
                            $pl->execute([$itemId]);
                            $prim = $pl->fetch();
                            $diff = $qty - $oldQty;
                            if ($prim && (int)$prim['qty'] + $diff < 0) {
                                $diff = -(int)$prim['qty'];          // clamp: primary can only go to 0
                                $qty  = $oldQty + $diff;
                            }
                            $update->execute([$name,$cat,$unit,$loc,$qty,$minq,$presets,$activeV,$itemId]);
                            if ($prim) {
                                $primLabel = $loc !== '' ? $loc : $prim['label'];
                                db()->prepare('UPDATE item_locations SET qty = qty + ?, label = ? WHERE id = ?')
                                    ->execute([$diff, $primLabel, $prim['id']]);
                                $primId = (int)$prim['id'];
                            } else {   // shouldn't happen post-migration, but heal if it does
                                $primLabel = $loc !== '' ? $loc : 'Main';
                                db()->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary) VALUES (?,?,?,1)')
                                    ->execute([$itemId, $primLabel, $qty]);
                                $primId = (int) db()->lastInsertId();
                            }
                            record_movement($itemId, (int)$me['id'], $me['name'], 'adjust', $diff, $qty, 'CSV import', null, $primId, $primLabel);
                        } else {
                            $insert->execute([$sku,$name,$cat,$unit,$loc,$qty,$minq,$presets,$activeV]);
                            $itemId = (int) db()->lastInsertId();
                            $primLabel = $loc !== '' ? $loc : 'Main';
                            db()->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary) VALUES (?,?,?,1)')
                                ->execute([$itemId, $primLabel, $qty]);
                            $primId = (int) db()->lastInsertId();
                            record_movement($itemId, (int)$me['id'], $me['name'], 'adjust', $qty, $qty, 'CSV import', null, $primId, $primLabel);
                        }
                        $added++;
                    } catch (PDOException $e) { $skipped++; }
                }
                $report = t('csv.report', ['n' => $added]) . ($skipped ? ' ' . t('csv.skipped', ['n' => $skipped]) : '');
            }
        }
        if (is_resource($fh)) fclose($fh);
    }
}

header_html(t('csv.title'), 'items', base_url('admin/index.php'));
?>
<div class="bar"><h1><?= te('csv.title') ?></h1><a class="btn ghost" href="<?= e(base_url('admin/index.php')) ?>"><?= te('common.back') ?></a></div>

<div class="menu" style="margin-bottom:18px">
  <a href="<?= e(base_url('admin/items_csv.php?action=export')) ?>"><span class="ic"><?= icon('download') ?></span><?= te('items.export') ?><span class="go"><?= icon('chevron') ?></span></a>
  <a href="<?= e(base_url('admin/items_csv.php?action=template')) ?>"><span class="ic"><?= icon('file') ?></span><?= te('items.template') ?><span class="go"><?= icon('chevron') ?></span></a>
</div>

<form class="card form" method="post" enctype="multipart/form-data">
  <h1><?= te('items.import') ?></h1>
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <?php if ($report): ?><p style="color:var(--ok)"><?= e($report) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <label><?= te('csv.file') ?><input type="file" name="csv" accept=".csv,text/csv" required></label>
  <button class="btn primary" type="submit"><?= te('csv.import_btn') ?></button>
  <p class="note" style="margin-top:12px"><?= strtr(te('csv.match'), ['{sku}' => '<code>sku</code>']) ?></p>
  <p class="note"><?= strtr(te('csv.cols'), ['{cols}' => '<code>' . e(implode(', ', $COLS)) . '</code>']) ?></p>
  <p class="note"><?= te('csv.cols_en') ?></p>
</form>
<?php footer_html('items');
