<?php
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../lib/upload.php';
$me = require_admin();

$id = (int)($_GET['id'] ?? 0);
$item = ['id'=>0,'sku'=>'','name'=>'','category'=>'','unit'=>'pcs','location'=>'','qty'=>0,'min_qty'=>0,'presets'=>'1,5,10,25','image_path'=>null,'active'=>1];
if ($id) {
    $st = db()->prepare('SELECT * FROM items WHERE id = ?');
    $st->execute([$id]);
    $item = $st->fetch() ?: $item;
}
$hasColor = (bool)db()->query("SHOW COLUMNS FROM items LIKE 'color'")->fetch();

$err = '';

/**
 * Should a new item's rack be ticked as a packing rack (Settings → Packing racks)?
 * Only for a rack no item uses yet — an existing rack left unticked was a choice —
 * and only while the shop hasn't narrowed the list itself: no packing racks set yet,
 * or every item's main rack already is one (the setup the wizard and demo create).
 * Untick any rack in Settings and new racks stop being added. Runs before the insert.
 */
function new_rack_joins_packing_bay(string $label): bool {
    $bay = get_packing_bay_labels();
    if (in_array($label, $bay, true)) return false;
    $st = db()->prepare('SELECT 1 FROM item_locations WHERE label = ? LIMIT 1');
    $st->execute([$label]);
    if ($st->fetchColumn()) return false;
    if (!$bay) return true;
    $mains = db()->query('SELECT DISTINCT l.label FROM item_locations l JOIN items i ON i.id = l.item_id
                          WHERE l.is_primary = 1 AND l.active = 1 AND i.active = 1')->fetchAll(PDO::FETCH_COLUMN);
    return !array_diff($mains, $bay);
}

// Delete this SKU (only if it has no pick history, to protect the audit log).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete' && $id) {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = t('item.err_expired'); }
    else {
        $c = db()->prepare('SELECT COUNT(*) FROM movements WHERE item_id=?');
        $c->execute([$id]);
        $has = (int) $c->fetchColumn();
        if ($has > 0) {
            $err = t('item.err_has_history', ['n' => $has]);
        } else {
            delete_item_image($item['image_path'] ?? null);
            db()->prepare('DELETE FROM items WHERE id=?')->execute([$id]);
            header('Location: ' . base_url('admin/index.php')); exit;
        }
    }
}

// Location actions: add / rename / hide / delete a location of this SKU.
// The primary location is the original printed QR (payload = bare SKU) and can
// only be renamed. Stock moves between locations via Adjust, never here.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with($_POST['action'] ?? '', 'loc_') && $id) {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = t('item.err_expired'); }
    else {
        $act   = $_POST['action'];
        $locId = (int)($_POST['loc_id'] ?? 0);
        $label = trim($_POST['loc_label'] ?? '');
        try {
            if ($act === 'loc_add') {
                if ($label === '') throw new RuntimeException(t('item.err_loc_name'));
                db()->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary, sort_order)
                               SELECT ?, ?, 0, 0, COALESCE(MAX(sort_order), 0) + 1
                               FROM item_locations WHERE item_id = ?')
                    ->execute([$id, $label, $id]);
            } else {
                $st = db()->prepare('SELECT * FROM item_locations WHERE id = ? AND item_id = ?');
                $st->execute([$locId, $id]);
                $loc = $st->fetch();
                if (!$loc) throw new RuntimeException(t('item.err_loc_missing'));
                if ($act === 'loc_rename') {
                    if ($label === '') throw new RuntimeException(t('item.err_loc_name'));
                    db()->prepare('UPDATE item_locations SET label = ? WHERE id = ?')->execute([$label, $locId]);
                    if ($loc['is_primary']) {   // keep the legacy items.location display in sync
                        db()->prepare('UPDATE items SET location = ? WHERE id = ?')->execute([$label, $id]);
                    }
                } elseif ($act === 'loc_toggle') {
                    if ($loc['is_primary']) throw new RuntimeException(t('item.err_primary_active'));
                    if ($loc['active'] && (int)$loc['qty'] !== 0) throw new RuntimeException(t('item.err_empty_first'));
                    db()->prepare('UPDATE item_locations SET active = ? WHERE id = ?')->execute([$loc['active'] ? 0 : 1, $locId]);
                } elseif ($act === 'loc_del') {
                    if ($loc['is_primary']) throw new RuntimeException(t('item.err_primary_delete'));
                    if ((int)$loc['qty'] !== 0) throw new RuntimeException(t('item.err_empty_first'));
                    // History keeps its label snapshot; the FK just goes NULL.
                    db()->prepare('DELETE FROM item_locations WHERE id = ?')->execute([$locId]);
                }
            }
            header('Location: ' . base_url('admin/item_edit.php?id=' . $id)); exit;
        } catch (RuntimeException $e) { $err = $e->getMessage(); }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array(($_POST['action'] ?? ''), ['delete'], true)
    && !str_starts_with($_POST['action'] ?? '', 'loc_')) {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = t('item.err_expired'); }
    else {
        $f = [
            'sku'      => trim($_POST['sku'] ?? ''),
            'name'     => trim($_POST['name'] ?? ''),
            'category' => trim($_POST['category'] ?? ''),
            'unit'     => trim($_POST['unit'] ?? 'pcs'),
            'location' => trim($_POST['location'] ?? ''),
            'qty'      => max(0, (int)($_POST['qty'] ?? 0)),
            'min_qty'  => max(0, (int)($_POST['min_qty'] ?? 0)),
            // Quick presets are no longer on the form: keep what the item has (new items get the default).
            'presets'  => (string)($item['presets'] ?? '1,5,10,25'),
            'active'   => isset($_POST['active']) ? 1 : 0,
        ];
        $color = strtolower(trim($_POST['color'] ?? ''));
        $color = preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : null;
        $imagePath = $item['image_path'] ?? null;   // keep current by default
        // Stock only changes via Adjust — ignore any posted qty when editing an existing SKU.
        // Location labels are managed in the Locations card below, not on this form.
        if ($id) { $f['qty'] = (int)($item['qty'] ?? 0); $f['location'] = (string)($item['location'] ?? ''); }

        if ($f['sku'] === '' || $f['name'] === '') {
            $err = t('item.err_required');
        } else {
            try {
                // Handle photo: replace if a new file came in, or remove if asked.
                if (!empty($_FILES['photo']['name'])) {
                    $new = save_uploaded_image($_FILES['photo']);
                    delete_item_image($imagePath);
                    $imagePath = $new;
                } elseif (!empty($_POST['remove_photo'])) {
                    delete_item_image($imagePath);
                    $imagePath = null;
                }

                if ($id) {
                    $sql = 'UPDATE items SET sku=?,name=?,category=?,unit=?,location=?,qty=?,min_qty=?,presets=?,image_path=?,active=? WHERE id=?';
                    db()->prepare($sql)->execute([$f['sku'],$f['name'],$f['category'],$f['unit'],$f['location'],$f['qty'],$f['min_qty'],$f['presets'],$imagePath,$f['active'],$id]);
                    // (Quantity is unchanged here — stock moves only through Adjust.)
                    if ($hasColor) db()->prepare('UPDATE items SET color=? WHERE id=?')->execute([$color, $id]);
                } else {
                    // The rack becomes the primary location — it answers to the bare-SKU QR.
                    // items.location mirrors its label, so a blank Location reads "Main" in both.
                    $primLabel = $f['location'] !== '' ? $f['location'] : 'Main';
                    $f['location'] = $primLabel;
                    $autoBay = new_rack_joins_packing_bay($primLabel);
                    $pdo = db();
                    $pdo->beginTransaction();
                    try {
                        $sql = 'INSERT INTO items (sku,name,category,unit,location,qty,min_qty,presets,image_path,active) VALUES (?,?,?,?,?,?,?,?,?,?)';
                        $pdo->prepare($sql)->execute([$f['sku'],$f['name'],$f['category'],$f['unit'],$f['location'],$f['qty'],$f['min_qty'],$f['presets'],$imagePath,$f['active']]);
                        $newId = (int) $pdo->lastInsertId();
                        if ($hasColor) $pdo->prepare('UPDATE items SET color=? WHERE id=?')->execute([$color, $newId]);
                        $pdo->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary) VALUES (?,?,?,1)')
                            ->execute([$newId, $primLabel, $f['qty']]);
                        $primId = (int) $pdo->lastInsertId();
                        record_movement($newId, (int)$me['id'], $me['name'], 'adjust', $f['qty'], $f['qty'], 'Initial stock', null, $primId, $primLabel);
                        if ($autoBay) set_packing_bay_labels(array_merge(get_packing_bay_labels(), [$primLabel]));
                        $pdo->commit();
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        throw $e;
                    }
                }
                header('Location: ' . base_url('admin/index.php'));
                exit;
            } catch (PDOException $e) {
                $err = str_contains($e->getMessage(), 'Duplicate') ? t('item.err_dup') : t('item.err_save');
            } catch (RuntimeException $e) {
                $err = $e->getMessage();
            }
        }
        $item = array_merge($item, $f, ['image_path' => $imagePath]);
    }
}

$imgUrl = item_img_url($item['image_path'] ?? null);
$locs = $id ? get_item_locations($id, false) : [];   // include hidden ones so they can be re-shown

header_html($id ? t('item.edit') : t('item.new'), 'items', base_url('admin/index.php'));
?>
<form class="card form" method="post" enctype="multipart/form-data">
  <h1><?= $id ? te('item.edit') : te('item.new') ?></h1>
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

  <label><?= te('item.photo') ?>
    <div class="photo-edit">
      <span class="photo-prev" id="prev"<?= $imgUrl ? ' style="background-image:url('.e($imgUrl).')"' : '' ?>><?= $imgUrl ? '' : icon('box') ?></span>
      <div>
        <input type="file" name="photo" accept="image/*" id="photo">
        <?php if ($imgUrl): ?>
          <label class="check" style="margin-top:8px"><input type="checkbox" name="remove_photo"> <?= te('item.remove_photo') ?></label>
        <?php endif; ?>
      </div>
    </div>
  </label>

  <label><?= te('common.sku') ?>
    <input name="sku" value="<?= e($item['sku']) ?>" required>
  </label>
  <label><?= te('item.name') ?>
    <input name="name" value="<?= e($item['name']) ?>" required>
  </label>
  <?php if ($id): ?>
    <?php /* Location + quantity live in the Locations card below — one source of truth. */ ?>
    <div class="row">
      <label><?= te('item.category') ?><input name="category" value="<?= e($item['category']) ?>"></label>
      <label><?= te('item.unit') ?><input name="unit" value="<?= e($item['unit']) ?>"></label>
      <label><?= te('item.min_qty') ?><input name="min_qty" type="number" min="0" value="<?= (int)$item['min_qty'] ?>"></label>
    </div>
  <?php else: ?>
    <div class="row">
      <label><?= te('item.category') ?><input name="category" value="<?= e($item['category']) ?>"></label>
      <label><?= te('item.location') ?><input name="location" value="<?= e($item['location']) ?>"></label>
    </div>
    <div class="row">
      <label><?= te('item.unit') ?><input name="unit" value="<?= e($item['unit']) ?>"></label>
      <label><?= te('item.qty') ?><input name="qty" type="number" min="0" value="<?= (int)$item['qty'] ?>"></label>
      <label><?= te('item.min_qty') ?><input name="min_qty" type="number" min="0" value="<?= (int)$item['min_qty'] ?>"></label>
    </div>
  <?php endif; ?>
  <?php if ($hasColor): $cur = (string)($item['color'] ?? ''); ?>
  <fieldset class="sc-pick"><legend><?= te('item.colour') ?></legend>
    <label title="<?= te('item.auto') ?>"><input type="radio" name="color" value=""<?= $cur === '' ? ' checked' : '' ?>><span class="auto"><?= te('item.auto') ?></span></label>
    <?php foreach (item_palette() as $c): ?>
      <label title="<?= e($c) ?>"><input type="radio" name="color" value="<?= e($c) ?>"<?= strcasecmp($cur, $c) === 0 ? ' checked' : '' ?>><span style="--sc:<?= e($c) ?>"></span></label>
    <?php endforeach; ?>
  </fieldset>
  <?php endif; ?>
  <label class="check"><input type="checkbox" name="active" <?= $item['active'] ? 'checked' : '' ?>> <?= te('item.active') ?></label>

  <div class="row end">
    <a class="btn ghost" href="<?= e(base_url('admin/index.php')) ?>"><?= te('common.cancel') ?></a>
    <button class="btn primary" type="submit"><?= te('common.save') ?></button>
  </div>
</form>

<?php if ($id): ?>
<div class="card form">
  <div class="row" style="align-items:baseline;justify-content:space-between;margin-bottom:4px">
    <h1 style="font-size:18px;margin:0"><?= te('item.locs_title') ?></h1>
    <span class="note" style="margin:0"><strong><?= te('item.total', ['qty' => (int)$item['qty'] . ' ' . unit_label((string)$item['unit'], (int)$item['qty'])]) ?></strong></span>
  </div>
  <p class="note"><?= strtr(te('item.locs_note'), [
    '{refill}' => '<a href="' . e(base_url('refill.php')) . '">' . te('nav.refill') . '</a>',
    '{adjust}' => '<a href="' . e(base_url('admin/adjust.php?id=' . $id)) . '">' . te('items.adjust') . '</a>']) ?></p>

  <?php foreach ($locs as $l): ?>
    <form method="post" class="row" style="align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;<?= $l['active'] ? '' : 'opacity:.55' ?>">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="loc_id" value="<?= (int)$l['id'] ?>">
      <label style="flex:1 1 160px;margin:0">
        <input name="loc_label" value="<?= e($l['label']) ?>" maxlength="60">
      </label>
      <span class="note" style="white-space:nowrap">
        <?= (int)$l['qty'] ?> <?= e(unit_label((string)$item['unit'], (int)$l['qty'])) ?>
        <?= $l['is_primary'] ? ' · ' . te('item.primary') : '' ?><?= $l['active'] ? '' : ' · ' . te('item.hidden') ?>
      </span>
      <a class="btn ghost" target="_blank" href="<?= e(base_url('admin/label.php?id=' . $id . '&loc=' . (int)$l['id'])) ?>"><?= icon('qr') ?> QR</a>
      <button class="btn" name="action" value="loc_rename" type="submit"><?= te('item.rename') ?></button>
      <?php if (!$l['is_primary']): ?>
        <button class="btn ghost" name="action" value="loc_toggle" type="submit"><?= $l['active'] ? te('item.hide') : te('item.show') ?></button>
        <?php if ((int)$l['qty'] === 0): ?>
          <button class="btn danger" name="action" value="loc_del" type="submit"><?= te('common.delete') ?></button>
        <?php endif; ?>
      <?php endif; ?>
    </form>
  <?php endforeach; ?>

  <form method="post" class="row" style="align-items:center;gap:8px;margin-top:6px">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label style="flex:1;margin:0">
      <input name="loc_label" placeholder="<?= te('item.new_loc') ?>" maxlength="60" required>
    </label>
    <button class="btn primary" name="action" value="loc_add" type="submit"><?= icon('plus') ?> <?= te('item.add_loc') ?></button>
  </form>
  <p class="note" style="margin-top:8px"><?= te('item.loc_hint') ?></p>
</div>

<a class="btn primary big" href="<?= e(base_url('admin/adjust.php?id=' . $id)) ?>" style="margin-bottom:14px"><?= icon('adjust') ?> <?= te('items.adjust') ?></a>

<form class="card" method="post" data-confirm="delete-sku">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="action" value="delete">
  <button class="btn danger" type="submit"><?= te('item.delete') ?></button>
  <span class="note" style="margin-left:10px"><?= te('item.delete_hint') ?></span>
</form>
<?php endif; ?>
<script>
  document.getElementById('photo').addEventListener('change', function(e){
    var f = e.target.files[0]; if (!f) return;
    var prev = document.getElementById('prev');
    prev.textContent = '';
    prev.style.backgroundImage = 'url(' + URL.createObjectURL(f) + ')';
  });
</script>
<?php footer_html('items');
