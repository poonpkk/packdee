<?php
require_once __DIR__ . '/../lib/layout.php';
$me = require_admin();

$editId = (int)($_GET['id'] ?? 0);
$row = ['id'=>0,'name'=>'','username'=>'','role'=>'picker','active'=>1];
if ($editId) {
    $st = db()->prepare('SELECT id,name,username,role,active FROM users WHERE id=?');
    $st->execute([$editId]);
    $row = $st->fetch() ?: $row;
}

$err = $ok = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = 'Session expired. Reload.'; }
    else {
        $id = (int)($_POST['id'] ?? 0);
        if ($id === (int)$me['id']) {
            $err = 'You can’t delete yourself.';
        } else {
            // History is preserved — each record keeps a snapshot of the user's name.
            db()->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
            header('Location: ' . base_url('admin/users.php')); exit;
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'delete') {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = 'Session expired. Reload.'; }
    else {
        $id       = (int)($_POST['id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $username = strtolower(trim($_POST['username'] ?? ''));
        $role     = ($_POST['role'] ?? 'picker') === 'admin' ? 'admin' : 'picker';
        $active   = isset($_POST['active']) ? 1 : 0;
        $pin      = trim($_POST['pin'] ?? '');

        // Safety: don't let an admin lock themselves out.
        if ($id === (int)$me['id'] && ($active === 0 || $role !== 'admin')) {
            $err = 'You can’t remove your own admin access.';
        } elseif ($name === '' || $username === '') {
            $err = 'Name and username required.';
        } elseif (!$id && $pin === '') {
            $err = 'PIN required.';
        } elseif ($pin !== '' && !preg_match('/^\d{4,8}$/', $pin)) {
            $err = 'PIN: 4–8 digits.';
        } else {
            try {
                if ($id) {
                    db()->prepare('UPDATE users SET name=?,username=?,role=?,active=? WHERE id=?')
                       ->execute([$name,$username,$role,$active,$id]);
                    if ($pin !== '') {
                        db()->prepare('UPDATE users SET pin_hash=? WHERE id=?')
                           ->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
                    }
                } else {
                    db()->prepare('INSERT INTO users (name,username,pin_hash,role,active) VALUES (?,?,?,?,?)')
                       ->execute([$name,$username,password_hash($pin, PASSWORD_DEFAULT),$role,$active]);
                }
                header('Location: ' . base_url('admin/users.php?saved=1')); exit;
            } catch (PDOException $e) {
                $err = str_contains($e->getMessage(), 'Duplicate') ? 'That username is taken.' : 'Couldn’t save.';
            }
        }
        $row = ['id'=>$id,'name'=>$name,'username'=>$username,'role'=>$role,'active'=>$active];
    }
}

$users = db()->query('SELECT id,name,username,role,active FROM users ORDER BY active DESC, role, name')->fetchAll();

header_html($editId ? 'Edit user' : 'Users', 'users', base_url('menu.php'));
?>
<div class="bar"><h1>Users</h1></div>
<?php if (($_GET['saved'] ?? '') === '1'): ?><p class="result ok" role="status" style="text-align:left">Saved.</p><?php endif; ?>

<div class="list" style="margin-bottom:18px">
  <?php foreach ($users as $usr): ?>
    <a class="itemrow <?= $usr['active'] ? '' : 'off' ?>" href="<?= e(base_url('admin/users.php?id='.$usr['id'])) ?>">
      <span class="thumb" style="border-radius:50%;font-weight:700"><?= e(name_initial($usr['name'])) ?></span>
      <span class="meta">
        <div class="nm"><?= e($usr['name']) ?> <span class="tag <?= $usr['role']==='admin'?'admin':'' ?>"><?= $usr['role']==='admin' ? 'Admin' : 'Packer' ?></span></div>
        <span class="sub">@<?= e($usr['username']) ?><?= $usr['active'] ? '' : ' · inactive' ?></span>
      </span>
      <span class="go"><?= icon('chevron') ?></span>
    </a>
  <?php endforeach; ?>
</div>

<form class="card form" method="post">
  <h1><?= $editId ? 'Edit user' : 'Add user' ?></h1>
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">

  <label>Name<input name="name" value="<?= e($row['name']) ?>" required></label>
  <div class="row">
    <label>Username<input name="username" autocapitalize="none" value="<?= e($row['username']) ?>" required></label>
    <label>Role
      <select name="role">
        <option value="picker" <?= $row['role']==='picker'?'selected':'' ?>>Packer</option>
        <option value="admin"  <?= $row['role']==='admin'?'selected':'' ?>>Admin</option>
      </select>
    </label>
  </div>
  <label><?= $editId ? 'New PIN (optional)' : 'PIN' ?>
    <input name="pin" placeholder="4–8 digits" type="password" inputmode="numeric" pattern="\d*" <?= $editId ? '' : 'required' ?>>
  </label>
  <label class="check"><input type="checkbox" name="active" <?= $row['active'] ? 'checked' : '' ?>> Active</label>

  <div class="row end" style="margin-top:6px">
    <?php if ($editId): ?><a class="btn ghost" href="<?= e(base_url('admin/users.php')) ?>">New user</a><?php endif; ?>
    <button class="btn primary" type="submit">Save</button>
  </div>
</form>

<?php if ($editId && $editId !== (int)$me['id']): ?>
<form class="card" method="post" data-confirm="delete-user">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="action" value="delete">
  <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
  <button class="btn danger" type="submit">Delete user</button>
  <span class="note" style="margin-left:10px">History is kept.</span>
</form>
<?php endif; ?>

<?php footer_html('users');
