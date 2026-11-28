<?php
/**
 * A parcel came back. Put its stock away in the condition it arrived in.
 *
 * Separate from cancel on purpose: cancel is "we changed our mind before it
 * shipped", return is "the customer had it and sent it back". Damaged/used
 * stock goes to its own location rather than being written off, so
 * items.qty stays equal to the sum of its locations — and that location can be
 * hidden from the summaries via the existing pin/hide if it's not sellable.
 */
require_once __DIR__ . '/../lib/orders.php';
$u = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.order.post_only')], 405);
$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
if (!check_csrf($body['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.order.session')], 403);

$orderId   = (int)($body['order_id'] ?? 0);
$condition = (string)($body['condition'] ?? '');
$label     = trim((string)($body['location'] ?? ''));

if ($orderId <= 0) json_out(['ok' => false, 'error' => t('api.order.invalid')], 400);
if (!in_array($condition, ['sealed', 'damaged', 'used'], true)) {
    json_out(['ok' => false, 'error' => t('api.order.choose_condition')], 422);
}
// '' = back where each line was packed from (the default until Settings names a returns location).

$pdo = db();
try {
    $pdo->beginTransaction();

    $st = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('api.order.not_found')], 404); }
    if (($order['ship_status'] ?? null) === 'returned') {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => t('api.order.already_returned')], 409);
    }
    if ($order['status'] !== 'packed') {
        $pdo->rollBack();
        json_out(['ok' => false, 'error' => t('api.order.return_packed_only')], 409);
    }

    $ref = order_ref($order);
    $lines = $pdo->prepare('SELECT oi.item_id, oi.qty, oi.location_id, i.name
                            FROM order_items oi JOIN items i ON i.id = oi.item_id
                            WHERE oi.order_id = ? ORDER BY oi.item_id');
    $lines->execute([$orderId]);

    $back = [];
    foreach ($lines->fetchAll() as $ln) {
        $qty = (int)$ln['qty'];
        if ($qty <= 0) continue;

        // Item row first, then its location — same lock order as api/pick.php.
        $ik = $pdo->prepare('SELECT qty FROM items WHERE id = ? FOR UPDATE');
        $ik->execute([(int)$ln['item_id']]);
        $itemQty = $ik->fetchColumn();
        if ($itemQty === false) continue;

        if ($label === '') {
            // Original location: the one it was packed from, else the primary.
            if ((int)$ln['location_id'] > 0) {
                $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? AND item_id = ? FOR UPDATE');
                $ls->execute([(int)$ln['location_id'], (int)$ln['item_id']]);
            } else {
                $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE item_id = ? AND active = 1
                                     ORDER BY is_primary DESC, sort_order, id LIMIT 1 FOR UPDATE');
                $ls->execute([(int)$ln['item_id']]);
            }
            $loc = $ls->fetch();
            if (!$loc) continue;
        } else {
            $ls = $pdo->prepare('SELECT id, label, qty FROM item_locations
                                 WHERE item_id = ? AND label = ? AND active = 1 FOR UPDATE');
            $ls->execute([(int)$ln['item_id'], $label]);
            $loc = $ls->fetch();
        }
        if (!$loc) {
            // First time anything came back to this place for this SKU.
            $pdo->prepare('INSERT INTO item_locations (item_id, label, qty, is_primary, sort_order)
                           VALUES (?,?,0,0,99)')->execute([(int)$ln['item_id'], $label]);
            $newId = (int)$pdo->lastInsertId();
            $ls2 = $pdo->prepare('SELECT id, label, qty FROM item_locations WHERE id = ? FOR UPDATE');
            $ls2->execute([$newId]);
            $loc = $ls2->fetch();
        }

        $newLoc  = (int)$loc['qty'] + $qty;
        $newItem = (int)$itemQty + $qty;
        $pdo->prepare('UPDATE item_locations SET qty = ? WHERE id = ?')->execute([$newLoc, $loc['id']]);
        $pdo->prepare('UPDATE items SET qty = ? WHERE id = ?')->execute([$newItem, (int)$ln['item_id']]);
        $pdo->prepare('INSERT INTO movements (item_id,user_id,user_name,type,delta,qty_after,source,note,tracking,location_id,location_label,order_id)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([(int)$ln['item_id'], $u['id'], $u['name'], 'restock', $qty, $newItem,
                       $order['source'], $ref . ' returned — ' . $condition,
                       $order['tracking'], (int)$loc['id'], $loc['label'], $orderId]);
        $back[] = ['name' => $ln['name'], 'qty' => $qty, 'location' => $loc['label']];
    }

    $pdo->prepare("UPDATE orders SET ship_status = 'returned', returned_at = NOW(), return_condition = ?
                   WHERE id = ?")->execute([$condition, $orderId]);
    $pdo->commit();

    json_out(['ok' => true, 'returned' => $back, 'condition' => $condition, 'location' => $label]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('order_return ' . $orderId . ': ' . $e->getMessage());
    json_out(['ok' => false, 'error' => t('common.err.generic')], 500);
}
