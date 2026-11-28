<?php
/** Admin: manage order sources (TikTok / Shopee / Manual / custom). */
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../lib/upload.php';
$me = require_admin();

$editId = (int)($_GET['id'] ?? 0);
$row = ['id'=>0,'label'=>'','color'=>'#4b5563','icon_path'=>null,'prompt_note'=>0,'require_tracking'=>0,'is_default'=>0,'active'=>1];
if ($editId) {
    $st = db()->prepare('SELECT * FROM pick_sources WHERE id=?');
    $st->execute([$editId]);
    $row = $st->fetch() ?: $row;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = t('item.err_expired'); }
    else {
        $action = $_POST['action'] ?? 'save';
        $id = (int)($_POST['id'] ?? 0);

        if ($action === 'delete' && $id) {
            $cur = db()->prepare('SELECT icon_path FROM pick_sources WHERE id=?'); $cur->execute([$id]);
            $ip = $cur->fetchColumn();
            if ($ip && str_starts_with($ip, 'uploads/')) delete_item_image($ip);
            db()->prepare('DELETE FROM pick_sources WHERE id=?')->execute([$id]);
            header('Location: ' . base_url('admin/sources.php')); exit;
        }

        if ($action === 'default' && $id) {
            db()->exec('UPDATE pick_sources SET is_default=0');
            db()->prepare('UPDATE pick_sources SET is_default=1, active=1 WHERE id=?')->execute([$id]);
            header('Location: ' . base_url('admin/sources.php')); exit;
        }

        // --- save (add / edit) ---
        $label = trim($_POST['label'] ?? '');
        $color = trim($_POST['color'] ?? '#4b5563');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#4b5563';
        $prompt = isset($_POST['prompt_note']) ? 1 : 0;
        $reqTrack = isset($_POST['require_tracking']) ? 1 : 0;
        $active = isset($_POST['active']) ? 1 : 0;
        $makeDefault = isset($_POST['is_default']) ? 1 : 0;
        $iconPath = $row['icon_path'] ?? null;

        if ($label === '') { $err = t('sources.err_label'); }
        else {
            try {
                if (!empty($_FILES['icon']['name'])) {
                    $iconPath = save_uploaded_image($_FILES['icon']);
                }
                if ($id) {
                    db()->prepare('UPDATE pick_sources SET label=?,color=?,icon_path=?,prompt_note=?,require_tracking=?,active=? WHERE id=?')
                        ->execute([$label,$color,$iconPath,$prompt,$reqTrack,$active,$id]);
                } else {
                    $max = (int) db()->query('SELECT COALESCE(MAX(sort_order),0) FROM pick_sources')->fetchColumn();
                    db()->prepare('INSERT INTO pick_sources (label,color,icon_path,prompt_note,require_tracking,active,sort_order) VALUES (?,?,?,?,?,?,?)')
                        ->execute([$label,$color,$iconPath,$prompt,$reqTrack,$active,$max+1]);
                    $id = (int) db()->lastInsertId();
                }
                if ($makeDefault) {
                    db()->exec('UPDATE pick_sources SET is_default=0');
                    db()->prepare('UPDATE pick_sources SET is_default=1 WHERE id=?')->execute([$id]);
                }
                header('Location: ' . base_url('admin/sources.php')); exit;
            } catch (RuntimeException $e) {
                $err = $e->getMessage();
            }
        }
        $row = ['id'=>$id,'label'=>$label,'color'=>$color,'icon_path'=>$iconPath,'prompt_note'=>$prompt,'require_tracking'=>$reqTrack,'is_default'=>$makeDefault,'active'=>$active];
    }
}

$sources = db()->query('SELECT * FROM pick_sources ORDER BY sort_order, id')->fetchAll();

header_html($editId ? t('sources.edit') : t('sources.title'), 'settings', base_url('admin/settings.php'));
?>
<div class="bar"><h1><?= te('sources.title') ?></h1></div>

<div class="list" style="margin-bottom:18px">
  <?php foreach ($sources as $s): ?>
    <div class="itemrow <?= $s['active'] ? '' : 'off' ?>">
      <span class="thumb" style="background:<?= e($s['color']) ?>;color:#fff;overflow:hidden">
        <?php if (!empty($s['icon_path'])): ?><img src="<?= e(base_url($s['icon_path'])) ?>" alt="" style="width:30px;height:30px;object-fit:contain"><?php else: ?><?= e(name_initial($s['label'])) ?><?php endif; ?>
      </span>
      <span class="meta">
        <div class="nm"><?= e($s['label']) ?>
          <?php if ($s['is_default']): ?><span class="tag"><?= te('sources.default') ?></span><?php endif; ?>
          <?php if ($s['prompt_note']): ?><span class="tag admin"><?= te('sources.note_req') ?></span><?php endif; ?>
          <?php if (!empty($s['require_tracking'])): ?><span class="tag admin"><?= te('sources.label_req') ?></span><?php endif; ?></div>
        <span class="sub"><?= e($s['color']) ?><?= $s['active'] ? '' : ' · ' . te('users.inactive') ?></span>
      </span>
      <span class="actions" style="display:flex;gap:10px;align-items:center">
        <?php if (!$s['is_default']): ?>
          <form method="post" style="margin:0">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="default">
            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <button class="btn ghost" style="padding:6px 10px;font-size:13px"><?= te('sources.make_default') ?></button>
          </form>
        <?php endif; ?>
        <a href="<?= e(base_url('admin/sources.php?id='.$s['id'])) ?>"><?= te('common.edit') ?></a>
      </span>
    </div>
  <?php endforeach; ?>
</div>

<form class="card form" method="post" enctype="multipart/form-data">
  <h1><?= $editId ? te('sources.edit') : te('sources.add') ?></h1>
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">

  <div class="row">
    <label><?= te('sources.label') ?><input name="label" value="<?= e($row['label']) ?>" required></label>
    <label><?= te('sources.colour') ?><input name="color" value="<?= e($row['color']) ?>" placeholder="#4b5563"></label>
  </div>
  <label><?= te('sources.icon') ?>
    <div class="photo-edit">
      <span class="photo-prev" style="background:<?= e($row['color']) ?><?= !empty($row['icon_path']) ? ';background-image:url('.e(base_url($row['icon_path'])).');background-size:30px;background-repeat:no-repeat;background-position:center' : '' ?>"><?= !empty($row['icon_path']) ? '' : '?' ?></span>
      <input type="file" name="icon" accept="image/*">
    </div>
  </label>
  <label class="check"><input type="checkbox" name="prompt_note" <?= $row['prompt_note'] ? 'checked' : '' ?>> <?= te('sources.req_note') ?></label>
  <label class="check"><input type="checkbox" name="require_tracking" <?= $row['require_tracking'] ? 'checked' : '' ?>> <?= te('sources.req_label') ?></label>
  <label class="check"><input type="checkbox" name="is_default" <?= $row['is_default'] ? 'checked' : '' ?>> <?= te('sources.is_default') ?></label>
  <label class="check"><input type="checkbox" name="active" <?= $row['active'] ? 'checked' : '' ?>> <?= te('sources.show') ?></label>

  <div class="row end">
    <?php if ($editId): ?><a class="btn ghost" href="<?= e(base_url('admin/sources.php')) ?>"><?= te('sources.new') ?></a><?php endif; ?>
    <button class="btn primary" type="submit"><?= te('common.save') ?></button>
  </div>
</form>

<?php if ($editId): ?>
<form class="card" method="post" data-confirm="delete-source">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="action" value="delete">
  <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
  <button class="btn danger" type="submit"><?= te('sources.delete') ?></button>
</form>
<?php endif; ?>
<?php footer_html('sources');
