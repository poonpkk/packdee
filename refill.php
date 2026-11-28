<?php
/**
 * Refill racks — move units from a shelf onto an item's packing rack in one tap.
 *
 * One card per item: how many are on its rack (amber under 10), where they come
 * from (chosen on purpose for every move, never guessed or remembered), and +10 / +20 / +40 / …
 * (40 is one full packing rack).
 * Every tap is a real move: the shelf goes down, the rack goes up, the total stays
 * the same. "Move between any two places" covers the rest (sealed box → shelf).
 *
 * Built to fit one phone screen without scrolling. Everything secondary opens as a
 * sheet; the result of each move shows in a toast with Undo.
 */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/stock.php';
$u = require_login();


$data = refill_cards();
$any  = move_any_options();
foreach ($data['cards'] as &$c) $c['sc'] = item_color((int)$c['item_id']);
unset($c);

header_html(t('refill.title'), 'refill', base_url('index.php'), ['i18n' => ['js.refill.']]);
?>
<div class="rf" id="refill"
     data-api="<?= e(base_url('api/move.php')) ?>"
     data-csrf="<?= e(csrf_token()) ?>"
     data-low="<?= RACK_LOW ?>">
  <?php if (!$data['cards']): ?>
    <div class="card">
      <p style="margin:0"><b><?= te('refill.none') ?></b></p>
      <p class="note"><?php if ($u['role'] === 'admin'): ?><?= te('refill.set_in') ?> <a href="<?= e(base_url('admin/settings.php')) ?>"><?= te('nav.settings') ?></a><?php else: ?><?= te('refill.ask_admin') ?><?php endif; ?></p>
    </div>
  <?php endif; ?>

  <div class="rf-cards" id="rfCards"></div>

  <?php if ($data['no_bay']): ?>
    <p class="note rf-nobay"><?= te('refill.no_bay', ['items' => implode(', ', $data['no_bay'])]) ?></p>
  <?php endif; ?>

  <button type="button" class="btn rf-any" data-act="any"><?= icon('move') ?> <?= te('refill.move') ?></button>
</div>
<div id="rfSheet"></div>
<div id="rfToast"></div>

<script>
window.RF_DATA = <?= json_encode(['cards' => $data['cards'], 'any' => $any], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= e(asset_url('assets/refill.js')) ?>"></script>
<?php footer_html('refill');
