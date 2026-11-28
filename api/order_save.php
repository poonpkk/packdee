<?php
/** Create or edit an order (its list of SKUs). Never touches stock — that only
 *  happens at pack-confirm in api/order_pack.php. JSON in, JSON out. */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.order.post_only')], 405);

$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.order.session')], 403);

$orderId  = (int)($body['order_id'] ?? 0);      // 0 = create
$source   = trim((string)($body['source'] ?? ''));
$note     = trim((string)($body['note'] ?? '')) ?: null;
$tracking = trim((string)($body['tracking'] ?? '')) ?: null;
$slip     = trim((string)($body['slip_image'] ?? '')) ?: null;
// Only accept a slip path we actually wrote (api/slip.php puts them under uploads/).
if ($slip !== null && strpos($slip, 'uploads/') !== 0) $slip = null;
$lines    = is_array($body['lines'] ?? null) ? $body['lines'] : [];

// A rack QR is not a shipping label. Storing one as a tracking number is what made
// a rack unpickable in the first place, so refuse it at the point of entry rather
// than leaving bad data behind for the lookup to trip over.
if (is_rack_code($tracking)) {
    json_out(['ok' => false, 'error' => t('ord.err.rack')], 422);
}


if ($source === '') json_out(['ok' => false, 'error' => t('ord.err.source')], 422);

// Scanning the same label twice means the parcel stack got shuffled — catching it
// here is the difference between packing a parcel twice and noticing. The picker
// gets told what the label already is and can say "different parcel, same number"
// (allow_duplicate), which a courier reusing a number does make happen.
if ($tracking !== null && empty($body['allow_duplicate'])) {
    if ($dup = tracking_in_use($tracking, $orderId)) {
        json_out(['ok' => false, 'reason' => 'duplicate', 'dup' => $dup,
                  'error' => $dup['message']], 409);
    }
}

$src = db()->prepare('SELECT label FROM pick_sources WHERE label = ? AND active = 1');
$src->execute([$source]);
if (!$src->fetchColumn()) json_out(['ok' => false, 'error' => t('api.order.unknown_source')], 422);

// Collapse duplicate lines for the same SKU and drop anything non-positive.
$want = [];
foreach ($lines as $l) {
    $itemId = (int)($l['item_id'] ?? 0);
    $qty    = (int)($l['qty'] ?? 0);
    if ($itemId <= 0 || $qty <= 0) continue;
    $want[$itemId] = ($want[$itemId] ?? 0) + $qty;
}
if (!$want) json_out(['ok' => false, 'error' => t('api.order.add_item')], 422);

// Every SKU must still exist and be active.
$in = implode(',', array_fill(0, count($want), '?'));
$chk = db()->prepare("SELECT id FROM items WHERE id IN ($in) AND active = 1");
$chk->execute(array_keys($want));
$valid = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
if (count($valid) !== count($want)) json_out(['ok' => false, 'error' => t('api.order.an_item_gone')], 422);

$pdo = db();
try {
    $pdo->beginTransaction();

    if ($orderId > 0) {
        $st = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $st->execute([$orderId]);
        $order = $st->fetch();
        if (!$order) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.not_found')], 404); }
        if (in_array($order['status'], ['packed', 'cancelled'], true)) {
            $pdo->rollBack();
            json_out(['ok' => false, 'error' => t('api.order.cant_edit', ['status' => order_status_labels()[order_display_status($order)] ?? $order['status']])], 409);
        }

        $pdo->prepare('UPDATE orders SET source = ?, note = ?, tracking = ?, slip_image = COALESCE(?, slip_image) WHERE id = ?')
            ->execute([$source, $note, $tracking, $slip, $orderId]);
        // Lines not in the new list are gone; the rest are upserted, keeping packed_qty.
        $del = $pdo->prepare("DELETE FROM order_items WHERE order_id = ? AND item_id NOT IN ($in)");
        $del->execute(array_merge([$orderId], array_keys($want)));
    } else {
        $pdo->prepare('INSERT INTO orders (source, tracking, bin, note, slip_image, user_id, user_name) VALUES (?,?,?,?,?,?,?)')
            ->execute([$source, $tracking, null, $note, $slip, $u['id'], $u['name']]);
        $orderId = (int)$pdo->lastInsertId();
    }

    // packed_qty = qty on the way in. The units were taken off the shelf before
    // this screen was ever opened, so there is no second scan to raise it later and
    // api/order_pack.php would otherwise refuse the order as incomplete forever.
    $up = $pdo->prepare('INSERT INTO order_items (order_id, item_id, qty, packed_qty) VALUES (?,?,?,?)
                         ON DUPLICATE KEY UPDATE qty = VALUES(qty), packed_qty = VALUES(qty)');
    foreach ($want as $itemId => $qty) $up->execute([$orderId, $itemId, $qty, $qty]);

    $pdo->commit();
    $order = get_order($orderId);
    json_out(['ok' => true, 'order' => order_json($order)]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => t('common.err.generic')], 500);
}
