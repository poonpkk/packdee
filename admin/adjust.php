<?php
/** Stock adjustment: add (new stock, returns) or remove (write-off) with a recorded reason.
 *  Admin only. Moving stock between two places is NOT an adjustment — that's
 *  Refill racks (refill.php → api/move.php), which takes it off one place and puts
 *  it on the other in one step. */
require_once __DIR__ . '/../lib/layout.php';
$me = require_admin();

/*
 * No "refill" or "moved to/from another location" reasons on purpose: refilling a
 * rack or moving stock between places is a move (Refill racks), which takes it off
 * one place and puts it on the other. An adjustment that only adds would create
 * stock that doesn't exist.
 */
$ADD_REASONS    = ['New stock arrived', 'Customer return', 'Returned from loan', 'Miscount', 'Other'];
$REMOVE_REASONS = ['Damaged', 'Expired', 'Lost / missing', 'Sample / giveaway', 'Lent out', 'Miscount', 'Other'];

// Name only in the dropdown — with several locations per SKU, showing one rack
// (and the item TOTAL beside it) read as that rack's count and misled. The
// Location dropdown underneath carries the real per-location numbers.
$items = db()->query('SELECT id, sku, name, location, unit, qty FROM items WHERE active=1 ORDER BY name')->fetchAll();
// Active locations per item, primary first — drives the Location dropdown.
$locsByItem = [];
foreach (db()->query('SELECT id, item_id, label, qty, is_primary FROM item_locations WHERE active=1
                      ORDER BY is_primary DESC, sort_order, id') as $l) {
    $locsByItem[(int)$l['item_id']][] = ['id'=>(int)$l['id'], 'label'=>$l['label'], 'qty'=>(int)$l['qty']];
}
$preId = (int)($_GET['id'] ?? 0);

$err = ''; $done = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? null)) { $err = 'Session expired. Reload.'; }
    else {
        $itemId  = (int)($_POST['item_id'] ?? 0);
        $locId   = (int)($_POST['location_id'] ?? 0);        // 0 = primary
        $dir     = ($_POST['direction'] ?? '') === 'remove' ? 'remove' : 'add';
        $qty     = (int)($_POST['qty'] ?? 0);
        $reason  = trim($_POST['reason'] ?? '');
        $note    = trim($_POST['note'] ?? '');
        $allowed = $dir === 'remove' ? $REMOVE_REASONS : $ADD_REASONS;

        if ($itemId <= 0)              $err = 'Choose an item.';
        elseif ($qty <= 0)            $err = 'Enter a quantity.';
        elseif (!in_array($reason, $allowed, true)) $err = 'Choose a reason.';
        elseif ($reason === 'Other' && $note === '') $err = 'Add a note for Other.';
        else {
            $pdo = db();
            try {
                $pdo->beginTransaction();
                // Lock the item row first — this serialises every pick/adjust on the SKU,
                // so locking the location row under it can't deadlock.
                $st = $pdo->prepare('SELECT name, qty FROM items WHERE id=? AND active=1 FOR UPDATE');
                $st->execute([$itemId]);
                $it = $st->fetch();
                if (!$it) { throw new RuntimeException('Item not found.'); }

                // Resolve the location chosen in the dropdown (0 → primary).
                if ($locId > 0) {
                    $s = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id=? AND item_id=? AND active=1 FOR UPDATE');
                    $s->execute([$locId, $itemId]);
                } else {
                    $s = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE item_id=? AND active=1
                                        ORDER BY is_primary DESC, sort_order, id LIMIT 1 FOR UPDATE');
                    $s->execute([$itemId]);
                }
                $loc = $s->fetch();
                if (!$loc) { throw new RuntimeException('Location not found. Reload.'); }

                $delta     = $dir === 'remove' ? -$qty : $qty;
                $newLocQty = (int)$loc['qty'] + $delta;
                if ($newLocQty < 0) { throw new RuntimeException("Only {$loc['qty']} at {$loc['label']}."); }
                $newQty = (int)$it['qty'] + $delta;

                $type = $dir === 'remove' ? 'adjust' : 'restock';
                $pdo->prepare('UPDATE item_locations SET qty=? WHERE id=?')->execute([$newLocQty, $loc['id']]);
                $pdo->prepare('UPDATE items SET qty=? WHERE id=?')->execute([$newQty, $itemId]);
                record_movement($itemId, (int)$me['id'], $me['name'], $type, $delta, $newQty, $reason,
                                ($note !== '' ? $note : null), (int)$loc['id'], $loc['label']);
                $pdo->commit();

                // Post/Redirect/Get so a refresh doesn't double-apply.
                header('Location: ' . base_url('admin/adjust.php?id=' . $itemId
                        . '&ok=1&dir=' . $dir . '&n=' . $qty . '&left=' . $newLocQty
                        . '&at=' . rawurlencode($loc['label'])));
                exit;
            } catch (RuntimeException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $err = $e->getMessage();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $err = 'Couldn’t save.';
            }
        }
        $preId = $itemId;
    }
}

if (($_GET['ok'] ?? '') === '1') {
    $done = ['dir' => ($_GET['dir'] ?? 'add'), 'n' => (int)($_GET['n'] ?? 0), 'left' => (int)($_GET['left'] ?? 0),
             'at' => trim($_GET['at'] ?? '')];
}

header_html('Adjust stock', 'items', base_url('admin/index.php'));
?>
<div class="bar"><h1>Adjust stock</h1>
  <a class="btn ghost" href="<?= e(base_url('admin/index.php')) ?>">Back</a></div>

<a class="card adj-moveto" href="<?= e(base_url('refill.php')) ?>">
  <b><?= icon('move') ?> Moving stock between locations? Use Refill racks.</b>
</a>

<?php if ($done): $tone = ($done['dir']==='remove') ? 'err' : 'ok'; ?>
  <div class="card" style="border-color:var(--<?= $tone ?>)">
    <p style="margin:0;font-weight:600;color:var(--<?= $tone ?>)">
      <?= $done['dir']==='remove' ? 'Removed' : 'Added' ?> <?= $done['n'] ?> · <?= $done['left'] ?> now <?= $done['at'] !== '' ? 'at ' . e($done['at']) : 'in stock' ?>.
    </p>
    <div class="row end" style="gap:10px;margin-top:12px">
      <a class="btn ghost" href="<?= e(base_url('admin/index.php')) ?>">Done</a>
      <a class="btn primary" href="<?= e(base_url('admin/adjust.php' . ($preId ? '?id='.$preId : ''))) ?>">Adjust another</a>
    </div>
  </div>
<?php endif; ?>

<form class="card form" method="post" id="adjForm">
  <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="direction" id="direction" value="add">

  <label>Item
    <select name="item_id" id="item_id" required>
      <option value="">Choose item…</option>
      <?php foreach ($items as $it): ?>
        <option value="<?= (int)$it['id'] ?>" data-qty="<?= (int)$it['qty'] ?>" data-unit="<?= e($it['unit']) ?>"
                <?= $preId===(int)$it['id']?'selected':'' ?>>
          <?= e($it['name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>

  <label id="locWrap" class="hidden">Location
    <select name="location_id" id="location_id"></select>
  </label>

  <div class="adj-toggle">
    <button type="button" class="adj-btn add sel" data-dir="add"><?= icon('plus') ?> Add</button>
    <button type="button" class="adj-btn remove" data-dir="remove"><?= icon('minus') ?> Remove</button>
  </div>

  <div class="row">
    <label>Quantity<input name="qty" id="qty" type="number" min="1" inputmode="numeric" required></label>
    <label>Current<input id="curQty" value="—" readonly></label>
  </div>

  <label>Reason
    <select name="reason" id="reason" required></select>
  </label>
  <label id="noteWrap">Note <span id="noteReq" class="req hidden">*</span>
    <input name="note" id="note" maxlength="160" placeholder="Note (optional)">
  </label>

  <button class="btn primary big" type="submit" id="confirmAdj">Save</button>
</form>

<script>
(function(){
  var REASONS = {
    add: <?= json_encode($ADD_REASONS) ?>,
    remove: <?= json_encode($REMOVE_REASONS) ?>
  };
  var LOCS = <?= json_encode($locsByItem) ?>;   // item_id -> [{id,label,qty}] primary first
  var dirEl = document.getElementById('direction');
  var reasonEl = document.getElementById('reason');
  var noteEl = document.getElementById('note');
  var noteReq = document.getElementById('noteReq');
  var itemEl = document.getElementById('item_id');
  var curEl = document.getElementById('curQty');
  var locWrap = document.getElementById('locWrap');
  var locEl = document.getElementById('location_id');
  var confirmBtn = document.getElementById('confirmAdj');

  function fillReasons(dir){
    reasonEl.innerHTML = '';
    REASONS[dir].forEach(function(r){
      var o = document.createElement('option'); o.value = r; o.textContent = r; reasonEl.appendChild(o);
    });
    onReasonChange();
  }
  function onReasonChange(){
    confirmBtn.textContent = dirEl.value === 'remove' ? 'Remove' : 'Add';
    var other = reasonEl.value === 'Other';
    noteReq.classList.toggle('hidden', !other);
    noteEl.required = other;
    noteEl.placeholder = other ? 'Reason required' : 'Note (optional)';
  }
  function setDir(dir){
    dirEl.value = dir;
    document.querySelectorAll('.adj-btn').forEach(function(b){ b.classList.toggle('sel', b.dataset.dir===dir); });
    fillReasons(dir);
  }
  // Rebuild the Location dropdown for the chosen item; hidden when there's only one.
  function fillLocs(){
    var locs = LOCS[itemEl.value] || [];
    locEl.innerHTML = '';
    locs.forEach(function(l){
      var o = document.createElement('option');
      o.value = l.id; o.textContent = l.label + ' · ' + l.qty; o.dataset.qty = l.qty;
      locEl.appendChild(o);
    });
    locWrap.classList.toggle('hidden', locs.length <= 1);
    showCur();
  }
  function showCur(){
    var o = itemEl.options[itemEl.selectedIndex];
    var lo = locEl.options[locEl.selectedIndex];
    var q = lo ? lo.dataset.qty : (o && o.dataset.qty !== undefined ? o.dataset.qty : null);
    curEl.value = (q !== null && q !== undefined) ? (q + ' ' + ((o && o.dataset.unit) || '')) : '—';
  }
  document.querySelectorAll('.adj-btn').forEach(function(b){ b.onclick = function(){ setDir(b.dataset.dir); }; });
  reasonEl.addEventListener('change', onReasonChange);
  itemEl.addEventListener('change', fillLocs);
  locEl.addEventListener('change', showCur);
  setDir('add'); fillLocs();
})();
</script>
<?php footer_html('items');
