<?php
/** Shop-wide preferences, plus this user's own view choices. Small on purpose —
 *  only things that change how the app reads, never what it stores.
 *  Each card posts on its own (hidden `form` field) so saving one never
 *  overwrites another with stale values. */
require_once __DIR__ . '/../lib/layout.php';
require_admin();

$labels = get_location_labels();
$msg = '';
$msgOk = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? null)) {
        $msg = 'Session expired. Reload.'; $msgOk = false;
    } else {
        switch ($_POST['form'] ?? '') {

            case 'bay':
                $picked = (array)($_POST['packing_bay'] ?? []);
                // Only keep labels that actually exist, so the Home card can't point at nothing.
                $picked = array_values(array_intersect($labels, array_map('strval', $picked)));
                set_packing_bay_labels($picked);

                if (isset($_POST['reset_name'])) {
                    set_setting('packing_bay_name', null);
                } else {
                    $name = trim((string)($_POST['bay_name'] ?? ''));
                    if (mb_strlen($name) > 24) $name = mb_substr($name, 0, 24);
                    set_setting('packing_bay_name', $name !== '' ? $name : null);
                }

                $msg = $picked ? 'Saved.' : 'Cleared.';
                break;

            case 'locs':
                $states = (array)($_POST['loc_state'] ?? []);
                // Grouped shelves appear under the shelf name, so pin/hide operate on
                // display names rather than raw labels.
                $shown  = get_display_locations();
                // The up/down buttons rewrite this field with the intended pin order.
                // Browsers submit newlines in form fields as CRLF, so split on either —
                // matching on "\n" alone leaves a trailing \r and nothing lines up.
                $order  = array_values(array_filter(array_map(
                    'trim', preg_split('/\r\n|\r|\n/', (string)($_POST['loc_order'] ?? ''))
                ), fn($s) => $s !== ''));
                $rank   = array_flip($order);
                // Every location's state comes from the selects; loc_order only RANKS the
                // pinned ones. (Driving the loop from loc_order instead meant a single
                // mismatched line silently discarded everyone else's setting.)
                $pinned = $hidden = [];
                foreach ($shown as $l) {
                    $s = (string)($states[$l] ?? 'show');
                    if ($s === 'pin')       $pinned[] = $l;
                    elseif ($s === 'hide')  $hidden[] = $l;
                }
                usort($pinned, fn($a, $b) => ($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX));
                set_location_display($pinned, $hidden);
                $msg = 'Saved.';
                break;

            case 'shelves':
                // Each location picks its parent shelf from a list (or "none"). A new
                // shelf name typed once becomes an option for every other location,
                // so a shelf can't be split in two by a typo.
                $newShelf = trim((string)($_POST['new_shelf'] ?? ''));
                if (mb_strlen($newShelf) > 60) $newShelf = mb_substr($newShelf, 0, 60);
                $map = [];
                foreach ((array)($_POST['parent'] ?? []) as $label => $parent) {
                    $label = (string)$label;
                    $parent = trim((string)$parent) === '__new__' ? $newShelf : trim((string)$parent);
                    if ($parent !== '' && in_array($label, $labels, true)) $map[$label] = $parent;
                }
                set_location_parents($map);
                $msg = 'Saved.';
                break;

            case 'returns':
                $rl = trim((string)($_POST['returns_location'] ?? ''));
                set_setting('returns_location', $rl !== '' ? $rl : null);
                $msg = 'Saved.';
                break;

            case 'view':
                if (isset($_POST['reset_view'])) {
                    reset_user_prefs();
                    $msg = 'Reset.';
                } else {
                    foreach (['loc_sort' => ['units','low','name'],
                              'sku_sort' => ['rack','low','name','sku','qty']] as $k => $allowed) {
                        $v = (string)($_POST[$k] ?? '');
                        if (in_array($v, $allowed, true)) set_user_pref($k, $v);
                    }
                    set_user_pref('compact_rows', isset($_POST['compact_rows']) ? '1' : '0');
                    $msg = 'Saved.';
                }
                break;
        }
    }
}

$bay      = get_packing_bay_labels();
$bayName  = get_packing_bay_name();
$pinned   = get_pinned_locations();
$hidden   = get_hidden_locations();
$parents   = get_location_parents();
$shelves   = array_values(array_unique(array_values($parents)));
sort($shelves, SORT_NATURAL | SORT_FLAG_CASE);
$returnsLoc = (string)get_setting('returns_location', '');
$locSort  = (string)get_user_pref('loc_sort', 'units');
$skuSort  = (string)get_user_pref('sku_sort', 'rack');
$compact  = get_user_pref('compact_rows', '0') === '1';

// What the Home card would say with no custom title — shown as the placeholder so
// the default is visible before you type over it.
$autoName = !$bay ? '' : (count($bay) === 1 ? 'At ' . $bay[0] : count($bay) . ' areas combined');

// The pin/hide list shows what Home shows: a shelf name stands in for its floors.
$shown   = get_display_locations();
// Pinned first (in their saved order), so the list reads the way Home will.
$ordered = array_merge(
    array_values(array_intersect($pinned, $shown)),
    array_values(array_diff($shown, $pinned))
);

header_html('Settings', 'settings', base_url('menu.php'));
?>
<div class="bar"><h1>Settings</h1></div>

<?php if ($msg): ?><p class="result <?= $msgOk ? 'ok' : 'err' ?>" style="text-align:left"><?= e($msg) ?></p><?php endif; ?>

<form class="card" method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="form" value="bay">
  <h1>Packing racks</h1>
  <p class="note" style="margin-bottom:12px">Choose which locations count as packing racks.</p>
  <?php if ($labels): ?>
    <div class="picklist-check">
      <?php foreach ($labels as $l): ?>
        <label class="pcheck">
          <input type="checkbox" name="packing_bay[]" value="<?= e($l) ?>" <?= in_array($l, $bay, true) ? 'checked' : '' ?>>
          <span><?= e($l) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <label>Title
      <input type="text" name="bay_name" maxlength="24" value="<?= e($bayName ?? '') ?>"
             placeholder="<?= e($autoName !== '' ? $autoName : 'Packing racks') ?>">
    </label>
    <p class="note">Leave blank for the default name.</p>
    <div class="btnrow">
      <button class="btn primary big" type="submit">Save</button>
      <?php if ($bayName !== null): ?>
        <button class="btn ghost" type="submit" name="reset_name" value="1">Reset to default</button>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <p class="err">No locations yet.</p>
  <?php endif; ?>
</form>

<?php if ($labels): ?>
<form class="card" method="post" id="locform">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="form" value="locs">
  <input type="hidden" name="loc_order" id="loc_order" value="">
  <h1>Stock by location</h1>
  <p class="note" style="margin-bottom:12px">Pin or hide locations in the list. Hidden ones still count in totals.</p>
  <div class="locsettings">
    <?php foreach ($ordered as $l):
      $state = in_array($l, $pinned, true) ? 'pin' : (in_array($l, $hidden, true) ? 'hide' : 'show'); ?>
      <div class="locset" data-label="<?= e($l) ?>">
        <span class="nm"><?= e($l) ?></span>
        <span class="mv">
          <button class="btn ghost tiny" type="button" data-mv="up" aria-label="Move up"><span style="display:inline-block;transform:rotate(180deg)"><?= icon('down') ?></span></button>
          <button class="btn ghost tiny" type="button" data-mv="down" aria-label="Move down"><?= icon('down') ?></button>
        </span>
        <select name="loc_state[<?= e($l) ?>]">
          <option value="pin"  <?= $state === 'pin'  ? 'selected' : '' ?>>Pin to top</option>
          <option value="show" <?= $state === 'show' ? 'selected' : '' ?>>Show</option>
          <option value="hide" <?= $state === 'hide' ? 'selected' : '' ?>>Hide</option>
        </select>
      </div>
    <?php endforeach; ?>
  </div>
  <button class="btn primary big" type="submit">Save</button>
</form>
<?php endif; ?>

<?php if ($labels): ?>
<form class="card" method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="form" value="shelves">
  <h1>Shelves</h1>
  <p class="note" style="margin-bottom:12px">Group locations under a shelf to scan them with one QR. Rack QR labels don’t change.</p>

  <label>New shelf
    <input type="text" name="new_shelf" id="newShelf" maxlength="60"
           placeholder="SHELF-A" autocomplete="off">
  </label>

  <div class="locsettings" id="shelfRows">
    <?php foreach ($labels as $l): $cur = $parents[$l] ?? ''; ?>
      <div class="locset">
        <span class="nm"><?= e($l) ?></span>
        <select name="parent[<?= e($l) ?>]" class="shelf-pick">
          <option value="" <?= $cur === '' ? 'selected' : '' ?>>No shelf</option>
          <?php foreach ($shelves as $s): ?>
            <option value="<?= e($s) ?>" <?= $cur === $s ? 'selected' : '' ?>><?= e($s) ?></option>
          <?php endforeach; ?>
          <option value="__new__">New shelf</option>
        </select>
      </div>
    <?php endforeach; ?>
  </div>

  <?php // Shows the parent/child result as a tree, so the grouping is visible before saving. ?>
  <div class="shelftree" id="shelfTree"></div>

  <div class="btnrow">
    <button class="btn primary big" type="submit">Save</button>
    <?php if ($shelves): ?>
      <a class="btn ghost" target="_blank" href="<?= e(base_url('admin/label.php?shelves=1')) ?>"><?= icon('printer') ?> Print shelf QRs</a>
    <?php endif; ?>
  </div>
</form>

<form class="card" method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="form" value="returns">
  <h1>Cancelled orders</h1>
  <p class="note" style="margin-bottom:12px">Where cancelled units go back to.</p>
  <label>Restock to
    <input type="text" name="returns_location" maxlength="60" list="returnLocs"
           placeholder="Original location" value="<?= e($returnsLoc) ?>">
  </label>
  <datalist id="returnLocs">
    <?php foreach ($labels as $l): ?><option value="<?= e($l) ?>"></option><?php endforeach; ?>
  </datalist>
  <button class="btn primary big" type="submit">Save</button>
</form>
<?php endif; ?>

<form class="card" method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="form" value="view">
  <h1>My view</h1>
  <p class="note" style="margin-bottom:12px">Your list sort preferences.</p>
  <label>Location sort
    <select name="loc_sort">
      <option value="units" <?= $locSort === 'units' ? 'selected' : '' ?>>Most stock</option>
      <option value="low"   <?= $locSort === 'low'   ? 'selected' : '' ?>>Lowest first</option>
      <option value="name"  <?= $locSort === 'name'  ? 'selected' : '' ?>>A–Z</option>
    </select>
  </label>
  <label>Item sort
    <select name="sku_sort">
      <option value="rack" <?= $skuSort === 'rack' ? 'selected' : '' ?>>Location</option>
      <option value="low"  <?= $skuSort === 'low'  ? 'selected' : '' ?>>Low stock first</option>
      <option value="name" <?= $skuSort === 'name' ? 'selected' : '' ?>>Name A–Z</option>
      <option value="sku"  <?= $skuSort === 'sku'  ? 'selected' : '' ?>>SKU code</option>
      <option value="qty"  <?= $skuSort === 'qty'  ? 'selected' : '' ?>>Most stock first</option>
    </select>
  </label>
  <label class="pcheck" style="margin-top:10px">
    <input type="checkbox" name="compact_rows" value="1" <?= $compact ? 'checked' : '' ?>>
    <span>Compact rows</span>
  </label>
  <div class="btnrow">
    <button class="btn primary big" type="submit">Save</button>
    <button class="btn ghost" type="submit" name="reset_view" value="1">Reset my view</button>
  </div>
</form>

<div class="card">
  <h1>Order sources</h1>
  <div class="menu">
    <a href="<?= e(base_url('admin/sources.php')) ?>"><span class="ic"><?= icon('tag') ?></span>Order sources<span class="go"><?= icon('chevron') ?></span></a>
  </div>
</div>

<script>
// Up/down reorder the pin list. The form carries the resulting order in a hidden field,
// so it still saves correctly if this script never runs (order = as rendered).
(function () {
  var form = document.getElementById('locform');
  if (!form) return;
  var list = form.querySelector('.locsettings');
  var order = document.getElementById('loc_order');

  list.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-mv]');
    if (!btn) return;
    var row = btn.closest('.locset');
    var sib = btn.dataset.mv === 'up' ? row.previousElementSibling : row.nextElementSibling;
    if (!sib) return;
    btn.dataset.mv === 'up' ? list.insertBefore(row, sib) : list.insertBefore(sib, row);
    sync();
  });

  function sync() {
    order.value = Array.prototype.map.call(
      list.querySelectorAll('.locset'), function (r) { return r.dataset.label; }
    ).join('\n');
  }
  // Kept in step on every move rather than only on submit, so the order is already
  // correct even if the form is submitted without firing a submit event.
  form.addEventListener('submit', sync);
  sync();
})();

// Shelves: keep the "new shelf" name in step with the dropdowns, and draw the
// resulting parent → children tree so the grouping is visible before saving.
(function () {
  var rows = document.getElementById('shelfRows');
  if (!rows) return;
  var newName = document.getElementById('newShelf');
  var tree = document.getElementById('shelfTree');

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function nameFor(sel) {
    return sel.value === '__new__' ? (newName.value.trim() || 'Unnamed shelf') : sel.value;
  }

  function draw() {
    var groups = {}, loose = [];
    rows.querySelectorAll('.locset').forEach(function (r) {
      var label = r.querySelector('.nm').textContent.trim();
      var shelf = nameFor(r.querySelector('select'));
      if (shelf) (groups[shelf] = groups[shelf] || []).push(label);
      else loose.push(label);
    });
    var html = '';
    Object.keys(groups).sort().forEach(function (s) {
      html += '<div class="st-shelf"><b>' + esc(s) + '</b>'
            + '<span class="st-count">' + groups[s].length + ' '
            + (groups[s].length === 1 ? 'location' : 'locations') + '</span>'
            + groups[s].map(function (c) { return '<div class="st-kid">' + esc(c) + '</div>'; }).join('')
            + '</div>';
    });
    if (loose.length) {
      html += '<div class="st-loose">Not in a shelf: ' + loose.map(esc).join(' · ') + '</div>';
    }
    tree.innerHTML = html || '<div class="st-loose">No shelves yet.</div>';
  }

  rows.addEventListener('change', draw);
  if (newName) newName.addEventListener('input', draw);
  draw();
})();
</script>
<?php footer_html('settings');
