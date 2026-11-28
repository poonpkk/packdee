<?php
/** Look up an item by its SKU/QR payload. Returns JSON.
 *  Payload "SKU" resolves to the primary location; "SKU@<id>" to that location. */
require_once __DIR__ . '/../lib/orders.php';
require_login();

$code = trim($_GET['code'] ?? '');
if ($code === '') json_out(['ok' => false, 'error' => t('api.item.no_code')], 400);

$p = parse_qr_payload($code);

// A shelf label answers "what's on this shelf?" across all of its floors. It can't
// be picked from (there's no single SKU), so the pick screen says so plainly.
if ($p['group'] !== null) {
    $g = get_group_stock($p['group']);
    if (!$g) json_out(['ok' => false, 'error' => t('api.item.unknown_shelf')], 404);
    json_out(['ok' => true, 'group' => $g]);
}

// The rack lookup comes FIRST, and that ordering is the whole point.
//
// It used to run after the tracking lookup, which meant a single order carrying a
// rack code as its "tracking" (one mis-scan of a rack QR at a label step is
// enough) made that rack permanently unpickable: every scan answered
// "that's a shipping label" and the picker could never get to the item.
//
// A rack QR is printed by this app and IS the SKU, so it can never be anything
// else. Only a code that matches no active SKU is worth testing against tracking.
$st = db()->prepare('SELECT id, sku, name, category, unit, location, qty, min_qty, presets, image_path
                     FROM items WHERE sku = ? AND active = 1');
$st->execute([$p['sku']]);
$item = $st->fetch();

if (!$item) {
    // A shipping label is the third kind of QR the app meets. Scanning a parcel that
    // came back should land on that parcel's order, not on "unknown code".
    $tr = db()->prepare("SELECT * FROM orders WHERE tracking = ? ORDER BY id DESC LIMIT 1");
    $tr->execute([$code]);
    if ($ord = $tr->fetch()) {
        $ord['lines'] = get_order_lines((int)$ord['id']);
        json_out(['ok' => true, 'order' => order_json($ord) + [
            'status_label' => order_status_labels()[order_display_status($ord)] ?? $ord['status'],
        ]]);
    }
    json_out(['ok' => false, 'error' => t('api.item.unknown_code')], 404);
}

$locs = get_item_locations((int)$item['id']);
$loc = null;
if ($p['location_id'] !== null) {
    foreach ($locs as $l) {
        if ((int)$l['id'] === $p['location_id']) { $loc = $l; break; }
    }
    if (!$loc) json_out(['ok' => false, 'error' => t('api.item.unknown_location')], 404);
} else {
    $loc = $locs[0] ?? null;   // primary first (bare-SKU labels land here)
}

// qty/location describe the scanned location; total_qty is the whole item.
$item['total_qty'] = (int)$item['qty'];
if ($loc) {
    $item['location_id'] = (int)$loc['id'];
    $item['location']    = $loc['label'];
    $item['qty']         = (int)$loc['qty'];
} else {
    $item['location_id'] = null;
}
$item['locations'] = array_map(fn($l) => [
    'id' => (int)$l['id'], 'label' => $l['label'], 'qty' => (int)$l['qty'], 'is_primary' => (int)$l['is_primary'],
], $locs);

$item['presets']   = array_values(array_filter(array_map('intval', explode(',', $item['presets']))));
$item['image_url'] = item_img_url($item['image_path'] ?? null);
// Units of this SKU already promised to unpacked orders — the pick screen warns
// about them so the same units aren't deducted here AND again at pack-confirm.
$item['open_order_qty'] = open_order_qty((int)$item['id']);
json_out(['ok' => true, 'item' => $item]);
