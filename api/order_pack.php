<?php
/** Confirm an order as packed: deduct every line's stock in ONE transaction and
 *  log a movement per line. This is the only place the order flow writes stock.
 *
 *  All-or-nothing: if any line is short, nothing is deducted and the order stays
 *  in 'packing' so it can be retried after a restock. Re-confirming an order
 *  that's already packed is rejected, so a double-tap can never deduct twice. */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.order.post_only')], 405);

$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.order.session')], 403);

$orderId  = (int)($body['order_id'] ?? 0);
$tracking = trim((string)($body['tracking'] ?? '')) ?: null;
$slip     = trim((string)($body['slip_image'] ?? '')) ?: null;
// Only accept a slip path we actually wrote (same guard as api/pick.php).
if ($slip !== null && strpos($slip, 'uploads/') !== 0) $slip = null;

if ($orderId <= 0) json_out(['ok' => false, 'error' => t('api.order.invalid')], 400);

$pdo = db();
try {
    $pdo->beginTransaction();

    $os = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
    $os->execute([$orderId]);
    $order = $os->fetch();
    if (!$order) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.not_found')], 404); }
    if ($order['status'] === 'packed') {
        $pdo->rollBack();
        json_out(['ok' => false, 'reason' => 'already', 'error' => t('api.order.already_packed')], 409);
    }
    if ($order['status'] === 'cancelled') { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.is_cancelled')], 409); }

    $tracking = $tracking ?: ($order['tracking'] ?: null);
    $slip     = $slip     ?: ($order['slip_image'] ?: null);

    // Same rule as a manual pick: shipping channels need a label on file.
    $rt = $pdo->prepare('SELECT require_tracking FROM pick_sources WHERE label = ? AND active = 1');
    $rt->execute([$order['source']]);
    if ((int)$rt->fetchColumn() === 1 && $tracking === null && $slip === null) {
        $pdo->rollBack();
        json_out(['ok' => false, 'reason' => 'tracking', 'error' => t('api.order.label_required')], 422);
    }

    // Fixed lock order (by item_id) so concurrent packs can't deadlock.
    $ls = $pdo->prepare('SELECT oi.*, i.name FROM order_items oi JOIN items i ON i.id = oi.item_id
                         WHERE oi.order_id = ? ORDER BY oi.item_id');
    $ls->execute([$orderId]);
    $lines = $ls->fetchAll();
    if (!$lines) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.no_items')], 422); }

    foreach ($lines as $l) {
        if ((int)$l['packed_qty'] < (int)$l['qty']) {
            $pdo->rollBack();
            json_out(['ok' => false, 'reason' => 'incomplete',
                      'error' => t('api.order.missing', ['n' => (int)$l['qty'] - (int)$l['packed_qty'], 'name' => $l['name']])], 422);
        }
    }

    // Pass 1: lock every item + location row and check stock before touching anything.
    $resolved = [];
    $short = [];
    foreach ($lines as $l) {
        $itemId = (int)$l['item_id'];
        $st = $pdo->prepare('SELECT id, name, qty FROM items WHERE id = ? AND active = 1 FOR UPDATE');
        $st->execute([$itemId]);
        $item = $st->fetch();
        if (!$item) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.item_gone', ['name' => $l['name']])], 409); }

        // Deduct from the rack the unit was scanned off, else the primary one.
        if (!empty($l['location_id'])) {
            $lq = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? AND item_id = ? AND active = 1 FOR UPDATE');
            $lq->execute([(int)$l['location_id'], $itemId]);
        } else {
            $lq = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE item_id = ? AND active = 1
                                 ORDER BY is_primary DESC, sort_order, id LIMIT 1 FOR UPDATE');
            $lq->execute([$itemId]);
        }
        $loc = $lq->fetch();
        if (!$loc) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.no_location', ['name' => $l['name']])], 409); }

        if ((int)$loc['qty'] < (int)$l['qty']) {
            $short[] = ['name' => $l['name'], 'need' => (int)$l['qty'], 'have' => (int)$loc['qty'], 'location' => $loc['label']];
        }
        $resolved[] = ['line' => $l, 'item' => $item, 'loc' => $loc];
    }
    if ($short) {
        $pdo->rollBack();
        $first = $short[0];
        json_out(['ok' => false, 'reason' => 'short', 'short' => $short,
                  'error' => t('ord.err.short', ['name' => $first['name'], 'need' => $first['need'], 'have' => $first['have']])], 409);
    }

    // Pass 2: deduct + log. Every row is already locked, so nothing can shift.
    $note = order_ref($order);
    $upLoc  = $pdo->prepare('UPDATE item_locations SET qty = qty - ? WHERE id = ?');
    $upItem = $pdo->prepare('UPDATE items SET qty = qty - ? WHERE id = ?');
    $mv = $pdo->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,tracking,slip_image,location_id,location_label,order_id)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($resolved as $r) {
        $qty = (int)$r['line']['qty'];
        $newTotal = (int)$r['item']['qty'] - $qty;
        $upLoc->execute([$qty, (int)$r['loc']['id']]);
        $upItem->execute([$qty, (int)$r['item']['id']]);
        $mv->execute([(int)$r['item']['id'], $u['id'], $u['name'], 'pick', -$qty, $newTotal,
                      $order['source'], $note, $tracking, $slip, (int)$r['loc']['id'], $r['loc']['label'], $orderId]);
    }

    $pdo->prepare("UPDATE orders SET status = 'packed', packed_at = NOW(), tracking = ?, slip_image = ? WHERE id = ?")
        ->execute([$tracking, $slip, $orderId]);

    $pdo->commit();
    json_out(['ok' => true, 'order' => order_json(get_order($orderId))]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => t('common.err.generic')], 500);
}
