<?php
require_once __DIR__ . '/lib/layout.php';
require_login();

// Newest first. Bump APP_VERSION in lib/db.php when you add an entry here.
$log = [
    ['1.0.0', '2026-11-14', [
        'First public release of PackDee, a free app by AI ดิวะ',
        'Pack: tap the items going in the box, then scan the shipping label with the phone camera; stock comes off the packing rack and every parcel is logged',
        'Stock in several locations per item, with Refill racks to move it between shelves and Count to check sealed parcels before handover',
        'Check: scan a rack QR or a shipping label to see stock or an order, without changing anything',
        'History: a full audit trail of who changed what and when, with editing, undo and CSV export',
        'Analytics: units packed, best sellers and order sources over any date range',
        'Printable QR labels for racks and shelves, CSV import and export for items',
    ]],
];

$cur = defined('APP_VERSION') ? APP_VERSION : '';
header_html('Changelog', '', base_url('index.php'));
?>
<div class="bar"><h1>What's new</h1>
  <a class="btn ghost" href="<?= e(base_url('index.php')) ?>">Back</a></div>

<?php foreach ($log as [$ver, $date, $items]): ?>
  <div class="card">
    <div style="display:flex;align-items:baseline;gap:10px;margin-bottom:8px">
      <strong style="font-size:17px">v<?= e($ver) ?></strong>
      <?php if ($ver === $cur): ?><span class="tag">current</span><?php endif; ?>
      <span class="note" style="margin-left:auto"><?= e($date) ?></span>
    </div>
    <ul style="margin:0;padding-left:18px;line-height:1.7">
      <?php foreach ($items as $it): ?><li><?= e($it) ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endforeach; ?>
<?php footer_html();
