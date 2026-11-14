<?php
/**
 * Pack — one screen for every parcel.
 *
 *   Single orders — one item per box. Tap it once; every label scanned after that
 *                   packs one parcel. The choice stays until you change it.
 *   Group orders  — two or more items. Tap what's in this box, scan its label;
 *                   the scan is the confirm, and the box clears for the next one.
 *
 * The camera is live as soon as the page opens, and the box ALWAYS starts empty: a
 * remembered recipe plus a label already in view would be a parcel nobody packed.
 * Stock comes off each item's packing rack (Settings → packing bay), and the shelf
 * shown on the tile is the one the server deducts — it is sent with the parcel and
 * verified, never re-guessed.
 *
 * Built to fit one phone screen (393×659 in iOS Safari) with no scrolling;
 * everything secondary opens as a sheet. assets/pack.js has the rules.
 *
 * Layout: camera-first. The title, ? and source float over the top of the
 * camera, the Single/Group segment over its lower edge; the box panel below
 * overlaps the camera slightly. CSS: the "Pack — camera-first" section of assets/app.css.
 */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/orders.php';
require_once __DIR__ . '/lib/stock.php';
$u = require_login();

$sources = array_map(fn($s) => [
    'label' => $s['label'], 'color' => $s['color'],
    'icon' => !empty($s['icon_path']) ? base_url($s['icon_path']) : '',
    'require_tracking' => (int)$s['require_tracking'] === 1,
    'prompt_note' => (int)$s['prompt_note'] === 1, 'is_default' => (int)$s['is_default'] === 1,
], get_pick_sources());

$bay   = bay_location_for_items();
$refill = refill_cards();
$fromByItem = [];
foreach ($refill['cards'] as $c) {
    // One card per bay shelf; the one Pack draws from is the one bay_location_for_items picked.
    if (($bay[$c['item_id']]['id'] ?? 0) === $c['to']['id']) {
        $fromByItem[$c['item_id']] = ['from' => $c['from'], 'from_id' => $c['from_id']];
    }
}

$items = [];
foreach (db()->query('SELECT id, sku, name FROM items WHERE active = 1 ORDER BY name')->fetchAll() as $it) {
    $id  = (int)$it['id'];
    $loc = $bay[$id] ?? null;
    if (!$loc) continue;                       // no active location at all: nothing to pack from
    $items[] = ['id' => $id, 'sku' => $it['sku'], 'name' => $it['name'], 'loc' => $loc,
                'from' => $fromByItem[$id]['from'] ?? [], 'from_id' => $fromByItem[$id]['from_id'] ?? 0,
                'color' => item_color($id)];
}

$data = [
    'csrf'    => csrf_token(),
    'api'     => ['pack' => base_url('api/pack.php'), 'cancel' => base_url('api/order_cancel.php'),
                  'move' => base_url('api/move.php'), 'slip' => base_url('api/slip.php')],
    'items'   => $items,
    'sources' => $sources,
    'today'   => todays_pack_counts() + ['list' => todays_parcels()],
    'low'     => 10,
    'me'      => $u['name'],
];

header_html('Pack', 'pack', null, ['body_class' => 'pk-page']);
?>
<div id="pkApp" class="pk" data-no-ptr>
  <div class="pk-cam" id="pkCam">
    <header class="pk-top">
      <h1>Pack</h1>
      <button type="button" class="pk-help" data-act="type" aria-label="Label won't scan? Type the tracking number" title="Label won't scan?">?</button>
      <button type="button" class="pk-src" data-act="src" aria-haspopup="true"><span class="sl"></span><span class="t">—</span> <?= icon('down') ?></button>
    </header>
    <div id="pkReader" class="pk-reader"></div>
    <div class="pk-frame" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
    <div class="pk-say" id="pkSay" aria-live="polite"></div>
    <div id="pkCamOver"></div>
    <div class="pk-seg" role="tablist" aria-label="Order type">
      <button type="button" role="tab" data-act="mode" data-mode="single"><b>Single orders</b><small>1 item</small></button>
      <button type="button" role="tab" data-act="mode" data-mode="group"><b>Group orders</b><small>2+ items</small></button>
    </div>
  </div>

  <div class="pk-panel">
    <div class="pk-boxhead"><span class="pk-lbl">In box</span><span class="pk-sum" id="pkSum"></span>
      <button type="button" class="pk-link" data-act="clear" id="pkClear" hidden>Clear</button></div>
    <div class="pk-tiles" id="pkTiles"></div>

    <div class="pk-strip">
      <div class="pk-last" id="pkLast" aria-live="polite"></div>
      <button type="button" class="pk-today" data-act="today" id="pkToday"></button>
    </div>

    <?php if (!$items): ?>
      <p class="note">Nothing to pack. Add items in Inventory.</p>
    <?php endif; ?>
  </div>
</div>
<div id="pkSheet"></div>
<div id="pkToast"></div>
<input type="file" id="pkSlipFile" accept="image/*" capture="environment" hidden>

<script id="pkData" type="application/json"><?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<script src="<?= e(asset_url('assets/pack.js')) ?>"></script>
<?php footer_html('pack');
