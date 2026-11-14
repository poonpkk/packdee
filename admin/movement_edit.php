<?php
/** Admin: correct or delete a single history record (typo fixes).
 *  Adjusts current stock so it stays accurate, and records who edited + when. */
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../lib/orders.php';
require_once __DIR__ . '/../lib/stock.php';
$me = require_admin();

$id = (int)($_GET['id'] ?? 0);

function load_movement(int $id): ?array {
    $st = db()->prepare(
        'SELECT m.*, i.name AS item_name, i.sku, i.location, i.unit,
                COALESCE(u.name, m.user_name) AS picker, e.name AS editor
         FROM movements m
         JOIN items i ON i.id = m.item_id
         LEFT JOIN users u ON u.id = m.user_id
         LEFT JOIN users e ON e.id = m.edited_by
         WHERE m.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Rebuild qty_after for every row of an item, anchored to current stock. */
function recompute_chain(PDO $pdo, int $itemId): void {
    $cur = $pdo->prepare('SELECT qty FROM items WHERE id = ?');
    $cur->execute([$itemId]);
    $running = (int) $cur->fetchColumn();
    $rows = $pdo->prepare('SELECT id, delta FROM movements WHERE item_id = ? ORDER BY created_at DESC, id DESC');
    $rows->execute([$itemId]);
    $upd = $pdo->prepare('UPDATE movements SET qty_after = ? WHERE id = ?');
    foreach ($rows as $r) {
        $upd->execute([$running, $r['id']]);
        $running -= (int) $r['delta'];
    }
}

$mv = load_movement($id);
if (!$mv) { http_response_code(404); exit('Record not found.'); }

/*
 * A move is two rows that only make sense together: editing or deleting one half
 * would change the item total and one shelf, which is exactly the drift a move
 * exists to avoid. So a move can only be reversed — moved back, as a new pair.
 */
$isMove = $mv['type'] === 'move';
$pair   = ($isMove && !empty($mv['transfer_id'])) ? get_move_pair(db(), (int)$mv['transfer_id']) : null;

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isMove) {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = 'Session expired. Reload.'; }
    elseif (($_POST['action'] ?? '') !== 'reverse' || !$pair) { $err = 'Reverse the move instead.'; }
    else {
        try {
            reverse_move(db(), (int)$mv['transfer_id'], $me);
            header('Location: ' . base_url('admin/history.php')); exit;
        } catch (RuntimeException $e) {
            $err = $e->getMessage();
        } catch (Throwable $e) {
            $err = 'Couldn’t reverse.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = 'Session expired. Reload.'; }
    else {
        $pdo = db();
        $sign = ((int)$mv['delta'] < 0) ? -1 : 1;     // keep pick/restock direction
        try {
            $pdo->beginTransaction();
            // Lock the item row so the stock maths is safe.
            $lk = $pdo->prepare('SELECT qty FROM items WHERE id = ? FOR UPDATE');
            $lk->execute([$mv['item_id']]);
            $curQty = (int) $lk->fetchColumn();

            // The location's count moves together with the item total. Movements
            // recorded before locations existed (location_id NULL) implicitly
            // lived on the primary location — fall back to it, or the two would drift.
            $locTarget = (int)($mv['location_id'] ?? 0);
            if (!$locTarget) {
                $pl = $pdo->prepare('SELECT id FROM item_locations WHERE item_id = ? AND is_primary = 1');
                $pl->execute([$mv['item_id']]);
                $locTarget = (int)$pl->fetchColumn();   // 0 if the item somehow has none
            }
            $locQty = null;
            if ($locTarget) {
                $ll = $pdo->prepare('SELECT qty FROM item_locations WHERE id = ? FOR UPDATE');
                $ll->execute([$locTarget]);
                $v = $ll->fetchColumn();
                $locQty = ($v === false) ? null : (int)$v;
            }

            if (($_POST['action'] ?? '') === 'delete') {
                $newQty = $curQty - (int)$mv['delta'];   // undo this movement's effect
                if ($newQty < 0) throw new RuntimeException('Would make stock negative.');
                if ($locQty !== null) {
                    $newLoc = $locQty - (int)$mv['delta'];
                    if ($newLoc < 0) throw new RuntimeException('Would make stock negative.');
                    $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLoc, $locTarget]);
                }
                $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newQty, $mv['item_id']]);
                $pdo->prepare('DELETE FROM movements WHERE id = ?')->execute([$id]);
                recompute_chain($pdo, (int)$mv['item_id']);
                $pdo->commit();
                header('Location: ' . base_url('admin/history.php')); exit;
            }

            // --- Save edit ---
            // 0 used to be silently rounded up to 1, so "set it to 0" looked like it
            // did nothing. A movement of 0 is meaningless, so say what to do instead.
            $mag = (int)($_POST['qty'] ?? 0);
            if ($mag < 1) {
                throw new RuntimeException($mv['order_id']
                    ? 'Can’t be 0. Cancel the order below, or delete the record.'
                    : 'Can’t be 0. Delete the record instead.');
            }
            $note     = trim($_POST['note'] ?? '');
            $source   = trim($_POST['source'] ?? '');
            $tracking = trim($_POST['tracking'] ?? '');
            $newDelta = $sign * $mag;
            $diff = $newDelta - (int)$mv['delta'];
            $newQty = $curQty + $diff;
            if ($newQty < 0) throw new RuntimeException('Would make stock negative.');
            if ($locQty !== null) {
                $newLoc = $locQty + $diff;
                if ($newLoc < 0) throw new RuntimeException('Would make stock negative.');
                $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLoc, $locTarget]);
            }

            $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newQty, $mv['item_id']]);
            $pdo->prepare('UPDATE movements SET delta = ?, source = ?, note = ?, tracking = ?, edited_by = ?, edited_at = NOW() WHERE id = ?')
                ->execute([$newDelta, $source ?: null, $note ?: null, $tracking ?: null, $me['id'], $id]);
            recompute_chain($pdo, (int)$mv['item_id']);
            $pdo->commit();
            header('Location: ' . base_url('admin/history.php')); exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $err = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $err = 'Couldn’t save.';
        }
        $mv = load_movement($id);   // refresh for redisplay
    }
}

$mag = abs((int)$mv['delta']);
$dir = ((int)$mv['delta'] < 0) ? 'Removed' : 'Added';

// If this record came from an order, offer to cancel that whole order from here —
// that's the honest way to undo it, versus editing one line down to nothing.
$ord = !empty($mv['order_id']) ? get_order((int)$mv['order_id']) : null;

header_html('Edit record', 'history', base_url('admin/history.php'));
?>
<div class="bar"><h1>Edit record</h1>
  <a class="btn ghost" href="<?= e(base_url('admin/history.php')) ?>">Back</a></div>

<?php if ($isMove): ?>
<div class="card">
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <p style="margin:0 0 8px"><strong><?= e($mv['item_name']) ?></strong> <span class="mono"><?= e($mv['sku']) ?></span></p>
  <?php $revBy = $pair ? move_reversed_by(db(), (int)$mv['transfer_id']) : null; ?>
  <?php if ($pair && $revBy): ?>
    <p style="margin:0 0 6px;font-size:16px">Moved <strong><?= (int)$pair['in']['delta'] ?></strong> from
      <strong><?= e($pair['out']['location_label']) ?></strong> to <strong><?= e($pair['in']['location_label']) ?></strong></p>
    <p class="note">Already reversed (move #<?= (int)$revBy ?>).</p>
  <?php elseif ($pair): ?>
    <p style="margin:0 0 6px;font-size:16px">Moved <strong><?= (int)$pair['in']['delta'] ?></strong> from
      <strong><?= e($pair['out']['location_label']) ?></strong> to <strong><?= e($pair['in']['location_label']) ?></strong></p>
    <p class="note">By <?= e($mv['picker']) ?> at <?= e($pair['in']['created_at']) ?>.</p>
    <p class="note">Part of a move. Reverse the move instead.</p>
    <form method="post" data-confirm="reverse-move" style="margin-top:12px">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="reverse">
      <button class="btn primary" type="submit">Reverse this move</button>
    </form>
  <?php else: ?>
    <p class="note">Incomplete move. Use Adjust stock.</p>
  <?php endif; ?>
</div>
<?php footer_html('history'); exit; endif; ?>

<form class="card form" method="post">
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

  <p class="note" style="margin-bottom:14px">
    <strong><?= e($mv['item_name']) ?></strong> <span class="mono"><?= e($mv['sku']) ?></span><br>
    <?= e($mv['location_label'] ?: $mv['location']) ?> · <?= e($dir) ?> · by <?= e($mv['picker']) ?> at <?= e($mv['created_at']) ?>
  </p>

  <label>Quantity
    <input name="qty" type="number" min="1" value="<?= $mag ?>" required>
  </label>
  <label>Source
    <input name="source" list="srcList" value="<?= e($mv['source']) ?>" placeholder="TikTok">
    <datalist id="srcList">
      <?php foreach (get_pick_sources(false) as $s): ?><option value="<?= e($s['label']) ?>"><?php endforeach; ?>
    </datalist>
  </label>
  <label>Tracking number
    <input name="tracking" value="<?= e($mv['tracking']) ?>" placeholder="Tracking number">
  </label>
  <?php if (!empty($mv['slip_image'])): ?>
    <p class="note">Label: <a href="<?= e(base_url($mv['slip_image'])) ?>" target="_blank"><?= icon("image") ?> View</a></p>
  <?php endif; ?>
  <label>Note
    <input name="note" value="<?= e($mv['note']) ?>">
  </label>

  <p class="note">Updates stock and logs your edit.</p>

  <div class="row end">
    <a class="btn ghost" href="<?= e(base_url('admin/history.php')) ?>">Cancel</a>
    <button class="btn primary" type="submit">Save</button>
  </div>
</form>

<?php if ($ord): ?>
<div class="card" id="orderPanel"
     data-api-cancel="<?= e(base_url('api/order_cancel.php')) ?>"
     data-csrf="<?= e(csrf_token()) ?>"
     data-order="<?= (int)$ord['id'] ?>"
     data-status="<?= e($ord['status']) ?>">
  <h1><?= e(order_ref($ord)) ?>
    <span class="ostatus <?= e($ord['status']) ?>"><?= e(ucfirst($ord['status'])) ?></span></h1>
  <p class="note">
    <?= e($ord['source']) ?><?= $ord['tracking'] ? ' · ' . e($ord['tracking']) : '' ?>
    · <?= count($ord['lines']) ?> item<?= count($ord['lines']) === 1 ? '' : 's' ?>
  </p>
  <div class="olines">
    <?php foreach ($ord['lines'] as $ln): ?>
      <div class="oline"><span><?= e($ln['name']) ?></span><b>×<?= (int)$ln['qty'] ?></b></div>
    <?php endforeach; ?>
  </div>

  <?php if ($ord['status'] === 'cancelled'): ?>
    <p class="result ok" style="text-align:left">Cancelled<?= !empty($ord['cancelled_at']) ? ' ' . e($ord['cancelled_at']) : '' ?>.</p>
  <?php else: ?>
    <p class="note">
      <?php if ($ord['status'] === 'packed'): ?>
        <?php $rl = trim((string)get_setting('returns_location')); ?>
        Cancel order? Units return to <?= $rl !== '' ? '<strong>' . e($rl) . '</strong>' : 'their location' ?>.
      <?php else: ?>
        No stock to return.
      <?php endif; ?>
    </p>
    <div class="btnrow">
      <button class="btn danger" type="button" id="cancelOrder">Cancel this order</button>
      <?php if ($ord['status'] === 'packed'): ?>
        <button class="btn ghost" type="button" id="cancelOrderNoStock">Cancel without restocking</button>
      <?php endif; ?>
    </div>
    <p id="cancelMsg" class="result"></p>
  <?php endif; ?>
</div>
<?php endif; ?>

<form class="card" method="post" data-confirm="delete-record">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="action" value="delete">
  <button class="btn danger" type="submit">Delete record</button>
  <span class="note" style="margin-left:10px">Removes the record and reverses its stock effect.</span>
</form>

<?php if ($ord): ?>
<script>
(function () {
  var p = document.getElementById('orderPanel');
  if (!p) return;
  var msg = document.getElementById('cancelMsg');

  function send(returnStock, btn) {
    btn.disabled = true;
    msg.className = 'result';
    msg.textContent = 'Cancelling…';
    fetch(p.dataset.apiCancel, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ csrf: p.dataset.csrf, order_id: +p.dataset.order,
                             return_stock: returnStock ? 1 : 0 })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { msg.className = 'result err'; msg.textContent = d.error || 'Couldn’t cancel.'; btn.disabled = false; return; }
      msg.className = 'result ok';
      msg.textContent = d.stock_returned
        ? 'Cancelled. ' + d.returned.map(function (x) { return x.qty + ' × ' + x.name + ' to ' + x.location; }).join(', ')
        : 'Cancelled.';
      setTimeout(function () { location.reload(); }, 1400);
    }).catch(function () {
      msg.className = 'result err'; msg.textContent = 'Offline. Nothing changed.'; btn.disabled = false;
    });
  }

  var a = document.getElementById('cancelOrder');
  if (a) a.onclick = function () { send(true, a); };
  var b = document.getElementById('cancelOrderNoStock');
  if (b) b.onclick = function () { send(false, b); };
})();
</script>
<?php endif; ?>

<?php if (!empty($mv['edited_at'])): ?>
  <p class="note">Edited by <strong><?= e($mv['editor']) ?></strong> at <?= e($mv['edited_at']) ?>.</p>
<?php endif; ?>
<?php footer_html('history');
